<?php

declare(strict_types=1);

namespace Hangar\Tests;

use Hangar\App;
use Hangar\Auth;
use Hangar\CockpitLink;
use Hangar\Db;
use Hangar\Env;
use Hangar\Http\Request;
use Hangar\Http\Response;
use Hangar\Secrets;
use Hangar\Time;

/** Anmeldung im Tactical Cockpit und Abfrage von Mitgliedschaften durch dessen Server. */
final class CockpitLinkTest extends DbTestCase
{
    private const KEY = 'cockpit-schluessel-nur-fuer-tests-0123456789';
    private const STATE = 'sssssssssssssssssssssssssssssssssssssssssss';
    private const VERIFIER = 'vvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvvv';
    private string $org;
    /** @var array<string,mixed> */
    private array $anna;

    protected function setUp(): void
    {
        parent::setUp();
        Env::set('COCKPIT_URL', 'https://cockpit.example.test');
        Env::set('COCKPIT_SECRET', self::KEY);
        $this->org = new_id();
        Db::insert('organizations', ['id' => $this->org, 'slug' => 'alpha', 'name' => 'Alpha', 'discord_guild_id' => 'g-a', 'created_by_id' => 'x']);
        $this->anna = $this->mkUser(['name' => 'Anna', 'membership_checked_at' => Time::nowDb()]);
        $this->join($this->anna['id'], ['nick' => 'eXpG_Anna']);
    }

    /** @param array<string,mixed> $extra */
    private function join(string $user, array $extra = []): void
    {
        Db::insert('org_memberships', $extra + ['user_id' => $user, 'org_id' => $this->org, 'role' => 'MEMBER', 'verified_at' => Time::nowDb()]);
    }

    private static function challenge(string $v = self::VERIFIER): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $v, true)), '+/', '-_'), '=');
    }

    /** @param array<string,string> $query @param array<string,string> $cookies */
    private function browser(?string $user, array $query, array $cookies = []): Response
    {
        if ($user !== null) {
            $cookies[Auth::COOKIE] = Auth::createSession($user)['token'];
        }
        return App::handle(new Request('GET', '/cockpit/anmelden', $query, [], [], $cookies));
    }

    /** @param array<string,mixed> $body */
    private function server(string $path, array $body, ?string $key = self::KEY, string $type = 'application/json'): Response
    {
        return App::handle(new Request('POST', "/api/cockpit/v1/$path", [], [], ['content-type' => $type] + ($key === null ? [] : ['authorization' => "Bearer $key"]), [], (string) json_encode($body)));
    }

    private function code(): string
    {
        $r = $this->browser($this->anna['id'], ['state' => self::STATE, 'challenge' => self::challenge()]);
        parse_str((string) parse_url($r->headers['Location'], PHP_URL_QUERY), $q);
        return (string) $q['code'];
    }

    /** @return array<string,mixed> */
    private function ask(string $user): array
    {
        return json_decode($this->server('users', ['ids' => [$user]])->body, true)['users'][0];
    }

    public function testLoginHandsOverIdentityAndOrgs(): void
    {
        $r = $this->browser($this->anna['id'], ['state' => self::STATE, 'challenge' => self::challenge(), 'redirect_uri' => 'https://boese.example']);
        $this->assertSame(302, $r->status);
        $this->assertStringStartsWith('https://cockpit.example.test/api/auth/manager/callback?', $r->headers['Location']);
        $this->assertSame('no-referrer', $r->headers['Referrer-Policy']);
        parse_str((string) parse_url($r->headers['Location'], PHP_URL_QUERY), $q);
        $this->assertSame(self::STATE, $q['state']);
        $this->assertNotContains($q['code'], $this->ids('cockpit_codes', 'code_hash'), 'nur der Prüfwert liegt in der Datenbank');

        $res = $this->server('token', ['code' => $q['code'], 'verifier' => self::VERIFIER]);
        $this->assertSame(200, $res->status);
        $user = json_decode($res->body, true)['user'];
        $this->assertSame(['id' => $this->anna['id'], 'state' => 'ok', 'discordId' => $this->anna['discord_id'], 'name' => 'Anna', 'orgs' => [
            ['id' => $this->org, 'slug' => 'alpha', 'name' => 'Alpha', 'nick' => 'eXpG_Anna', 'admin' => false, 'plan' => false, 'sos' => false],
        ]], $user);
        $this->assertSame(400, $this->server('token', ['code' => $q['code'], 'verifier' => self::VERIFIER])->status, 'gilt nur einmal');
    }

    public function testCodeNeedsSecretVerifierAndTime(): void
    {
        $code = $this->code();
        foreach ([null, 'falsch', ''] as $key) {
            $this->assertSame(401, $this->server('token', ['code' => $code, 'verifier' => self::VERIFIER], $key)->status);
        }
        $this->assertSame(415, $this->server('token', ['code' => $code], self::KEY, 'text/plain')->status);
        $this->assertSame(400, $this->server('token', ['code' => $code, 'verifier' => str_repeat('x', 43)])->status);
        $this->assertSame(400, $this->server('token', ['code' => $code, 'verifier' => self::VERIFIER])->status, 'ein Fehlversuch verbraucht den Code');
        $code = $this->code();
        Time::freeze(Time::now()->modify('+61 seconds'));
        $this->assertSame(400, $this->server('token', ['code' => $code, 'verifier' => self::VERIFIER])->status, 'abgelaufen');
        foreach ([[], ['code' => ['a']], ['code' => 5, 'verifier' => null]] as $bad) {
            $this->assertSame(400, $this->server('token', $bad)->status);
        }
    }

    public function testGuestLogsInFirstAndComesBack(): void
    {
        $r = $this->browser(null, ['state' => self::STATE, 'challenge' => self::challenge()]);
        $this->assertSame('/login', $r->headers['Location']);
        $cookie = array_values(array_filter($r->cookies, fn (array $c): bool => $c[0] === CockpitLink::COOKIE))[0];
        $this->assertTrue($cookie[2]['httponly']);
        $back = CockpitLink::afterLogin(new Request('GET', '/', [], [], [], [CockpitLink::COOKIE => $cookie[1]]));
        $this->assertSame('/cockpit/anmelden?state=' . self::STATE . '&challenge=' . self::challenge(), $back);
        foreach (['', 'x', '//boese.example', 'a.b', self::STATE . '.https://boese.example', self::STATE . '.' . self::challenge() . '.x'] as $bad) {
            $this->assertSame('/', CockpitLink::afterLogin(new Request('GET', '/', [], [], [], [CockpitLink::COOKIE => $bad])), $bad);
        }
        $this->assertSame(400, $this->browser($this->anna['id'], ['state' => 'kurz', 'challenge' => self::challenge()])->status);
    }

    public function testOffWithoutBothSettings(): void
    {
        foreach ([['COCKPIT_URL', ''], ['COCKPIT_SECRET', 'zu-kurz'], ['COCKPIT_URL', 'http://cockpit.example.test'], ['COCKPIT_URL', 'https://cockpit.example.test/pfad?x=1']] as [$k, $v]) {
            Env::set('COCKPIT_URL', 'https://cockpit.example.test');
            Env::set('COCKPIT_SECRET', self::KEY);
            Env::set($k, $v);
            $this->assertSame(404, $this->browser($this->anna['id'], ['state' => self::STATE, 'challenge' => self::challenge()])->status, $v);
            $this->assertSame(404, $this->server('users', ['ids' => []], $v)->status, $v);
        }
    }

    public function testRightsFollowTheMembership(): void
    {
        $lead = $this->mkUser(['membership_checked_at' => Time::nowDb()]);
        $this->join($lead['id'], ['role' => 'ADMIN']);
        $plan = $this->mkUser(['membership_checked_at' => Time::nowDb()]);
        $this->join($plan['id'], ['can_plan' => 1]);
        $flags = fn (string $id): array => [$this->ask($id)['orgs'][0]['admin'], $this->ask($id)['orgs'][0]['plan']];
        $this->assertSame([true, true], $flags($lead['id']));
        $this->assertSame([false, true], $flags($plan['id']));
        Db::run('DELETE FROM org_memberships WHERE user_id = ?', [$plan['id']]);
        $this->assertSame([], $this->ask($plan['id'])['orgs']);
        Db::run('DELETE FROM users WHERE id = ?', [$plan['id']]);
        $this->assertSame(['id' => $plan['id'], 'state' => 'gone'], $this->ask($plan['id']));
    }

    /** Die Rolle in Discord ist weg, der Bot hat die Liste schon angepasst, die Person öffnet den Manager aber nie wieder. */
    public function testNewerAllowlistOverrulesOldMembership(): void
    {
        $later = Time::db(Time::now()->modify('+1 minute'));
        Db::run("UPDATE organizations SET member_role_ids = '1', allowlist_synced_at = ? WHERE id = ?", [$later, $this->org]);
        $this->assertSame([], $this->ask($this->anna['id'])['orgs'], 'nicht mehr auf der Liste');
        Db::insert('org_allowed_members', ['org_id' => $this->org, 'discord_id' => $this->anna['discord_id']]);
        $this->assertCount(1, $this->ask($this->anna['id'])['orgs']);
        Db::run('DELETE FROM org_allowed_members');
        Db::run("UPDATE org_memberships SET role = 'ADMIN', admin_via_role = 1");
        $this->assertSame([], $this->ask($this->anna['id'])['orgs'], 'Leitung nur über eine Rolle: gilt genauso');
        Db::run('UPDATE org_memberships SET admin_via_role = 0');
        $this->assertCount(1, $this->ask($this->anna['id'])['orgs'], 'Server-Admins brauchen keine Rolle');
        Db::run("UPDATE org_memberships SET role = 'MEMBER', verified_at = ?", [Time::db(Time::now()->modify('+2 minutes'))]);
        $this->assertCount(1, $this->ask($this->anna['id'])['orgs'], 'frisch geprüfte Mitgliedschaft ist neuer als die Liste');
    }

    public function testAskingRepeatsTheDailyDiscordCheckButOnlyForAFew(): void
    {
        $discord = new FakeDiscord();
        $discord->install();
        $ids = [];
        for ($i = 0; $i < 7; $i++) {
            $u = $this->mkUser(['membership_checked_at' => Time::db(Time::now()->modify('-2 days'))]);
            Db::insert('accounts', ['id' => new_id(), 'user_id' => $u['id'], 'provider' => 'discord', 'provider_account_id' => $u['discord_id'], 'access_token' => Secrets::encrypt('t'), 'expires_at' => time() + 9999, 'scope' => FakeDiscord::SCOPES]);
            $this->join($u['id']);
            $ids[] = $u['id'];
        }
        $users = json_decode($this->server('users', ['ids' => $ids])->body, true)['users'];
        $this->assertSame([0, 0, 0, 0, 0, 1, 1], array_map(fn (array $u): int => count($u['orgs']), $users), 'fünf nicht mehr auf dem Server, zwei kommen nächstes Mal dran');
        $users = json_decode($this->server('users', ['ids' => $ids])->body, true)['users'];
        $this->assertSame([0, 0, 0, 0, 0, 0, 0], array_map(fn (array $u): int => count($u['orgs']), $users));
    }

    public function testBlockedByLoginGateAndBadInput(): void
    {
        Env::set('LOGIN_REQUIRES_ALLOWLIST', '1');
        $this->assertSame(['id' => $this->anna['id'], 'state' => 'blocked'], $this->ask($this->anna['id']));
        foreach ([[], ['ids' => 'x'], ['ids' => [1]], ['ids' => [str_repeat('x', 33)]], ['ids' => array_fill(0, 201, 'x')]] as $bad) {
            $this->assertSame(422, $this->server('users', $bad)->status);
        }
    }
}
