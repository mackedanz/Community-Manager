<?php

declare(strict_types=1);

namespace Hangar\Tests;

use Hangar\App;
use Hangar\Auth;
use Hangar\BotSettings;
use Hangar\Db;
use Hangar\Env;
use Hangar\Http\Client;
use Hangar\Http\NetworkError;
use Hangar\Http\Request;
use Hangar\Http\Response;
use Hangar\Time;

/** Notrufe aus dem Tactical Cockpit: Einstellungen, Posten über den Bot, Fehlerfälle. */
final class CockpitSosTest extends DbTestCase
{
    private const KEY = 'cockpit-schluessel-nur-fuer-tests-0123456789';
    private const ID = '11111111-2222-4333-8444-555555555555';
    private string $org;
    /** @var array<string,array{token:string,csrf:string}> */
    private array $u = [];
    /** @var list<array{method:string,url:string,body:array<string,mixed>}> */
    private array $sent = [];
    /** @var array{0:int,1:mixed}|null */
    private ?array $answer = null;
    private int $botRights = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Env::set('COCKPIT_URL', 'https://cockpit.example.test');
        Env::set('COCKPIT_SECRET', self::KEY);
        Env::set('DISCORD_BOT_TOKEN', 'bot-token');
        $this->org = new_id();
        Db::insert('organizations', ['id' => $this->org, 'slug' => 'alpha', 'name' => 'Alpha', 'discord_guild_id' => '900', 'created_by_id' => 'x']);
        foreach (['admin' => 'ADMIN', 'member' => 'MEMBER'] as $key => $role) {
            $user = $this->mkUser(['membership_checked_at' => Time::nowDb(), 'membership_status' => 'OK']);
            Db::insert('org_memberships', ['user_id' => $user['id'], 'org_id' => $this->org, 'role' => $role]);
            $this->u[$key] = ['token' => Auth::createSession($user['id'])['token'], 'csrf' => (string) Db::val('SELECT csrf_token FROM sessions WHERE user_id = ?', [$user['id']])];
        }
        Client::fake(function (string $method, string $url, array $headers, ?string $body): array {
            $json = static fn (mixed $b, int $s = 200): array => ['status' => $s, 'body' => (string) json_encode($b), 'headers' => []];
            if (str_contains($url, '/messages')) {
                $this->sent[] = ['method' => $method, 'url' => $url, 'body' => json_decode((string) $body, true)];
                if (($this->answer[0] ?? null) === 0) {
                    throw new NetworkError('weg');
                }
                return $this->answer !== null ? $json($this->answer[1], $this->answer[0]) : $json(['id' => '7001']);
            }
            return match (true) {
                str_ends_with($url, '/guilds/900/channels') => $json([['id' => '11', 'type' => 0, 'name' => 'notrufe'], ['id' => '12', 'type' => 0, 'name' => 'anders']]),
                str_ends_with($url, '/users/@me') => $json(['id' => '555']),
                str_ends_with($url, '/guilds/900/members/555') => $json(['roles' => ['20']]),
                str_ends_with($url, '/guilds/900/roles') => $json([['id' => '900', 'name' => '@everyone', 'position' => 0, 'permissions' => '0'], ['id' => '20', 'name' => 'Bot', 'position' => 5, 'managed' => true, 'permissions' => (string) $this->botRights], ['id' => '21', 'name' => 'Rettung', 'position' => 1, 'permissions' => '0'], ['id' => '22', 'name' => 'Offen', 'position' => 2, 'permissions' => '0', 'mentionable' => true]]),
                default => throw new \LogicException("Unerwarteter HTTP-Aufruf: $method $url"),
            };
        });
    }

    /** @param array<string,mixed> $post */
    private function web(string $method, string $path, string $as = 'admin', array $post = [], array $query = []): Response
    {
        return App::handle(new Request($method, $path, $query, $method === 'POST' ? $post + ['_csrf' => $this->u[$as]['csrf']] : [], [], [Auth::COOKIE => $this->u[$as]['token']], ''));
    }

    private function setting(string $name): ?string
    {
        return BotSettings::all($this->org)[$name] ?? null;
    }

    /** @param array<string,mixed> $extra */
    private function report(array $extra = [], ?string $key = self::KEY): Response
    {
        $body = $extra + ['org' => $this->org, 'id' => self::ID, 'closed' => false, 'drill' => false, 'text' => 'Notruf von Anna: Verletzt, Lorville', 'embed' => ['title' => 'Offen', 'color' => 255, 'fields' => [['name' => 'Ort', 'value' => 'Lorville', 'inline' => true]], 'timestamp' => '2026-12-28T12:00:00.000Z']];
        return App::handle(new Request('POST', '/api/cockpit/v1/sos', [], [], ['content-type' => 'application/json'] + ($key === null ? [] : ['authorization' => "Bearer $key"]), [], (string) json_encode($body)));
    }

    /** @param array<string,mixed> $extra @return array<string,mixed> */
    private function state(array $extra = []): array
    {
        $r = $this->report($extra);
        $this->assertSame(200, $r->status, $r->body);
        return json_decode($r->body, true);
    }

    public function testSettingsOnlyForAdminsAndOnlyKnownTargets(): void
    {
        $save = fn (array $post, string $as = 'admin'): Response => $this->web('POST', '/o/alpha/bot/save', $as, ['section' => 'notruf'] + $post);
        $this->assertSame(404, $save(['sosChannel' => '11'], 'member')->status);
        $this->assertSame(404, $this->web('POST', '/o/alpha/bot/sos/test', 'member')->status);
        $save(['sosChannel' => '99']);
        $save(['sosChannel' => '11', 'sosPing' => '900']);
        $this->assertNull($this->setting('sos_channel_id'), 'fremder Kanal und @everyone als Rolle werden abgelehnt');
        $save(['sosChannel' => '11', 'sosPing' => '21', 'sosDrills' => '1']);
        $this->assertSame(['11', '21', null], [$this->setting('sos_channel_id'), $this->setting('sos_ping'), $this->setting('sos_drills')]);
        $save(['sosChannel' => '11', 'sosPing' => 'here']);
        $this->assertSame(['here', '0'], [$this->setting('sos_ping'), $this->setting('sos_drills')]);
        $page = $this->web('GET', '/o/alpha/bot', 'admin', [], ['m' => 'notruf'])->body;
        $this->assertStringContainsString('Notruf-Kanal', $page);
        $this->assertStringContainsString('form="sos-test"', $page);
        $this->assertStringContainsString('/bot?m=notruf', $page);
        $this->assertStringNotContainsString('noch nicht verbunden', $page);
        Env::set('COCKPIT_URL', '');
        $page = $this->web('GET', '/o/alpha/bot', 'admin', [], ['m' => 'notruf'])->body;
        $this->assertStringContainsString('noch nicht verbunden', $page, 'ohne Cockpit einstellbar, aber mit Hinweis');
        $this->assertStringContainsString('Notruf-Kanal', $page);
    }

    public function testPageWarnsWhenThePingCannotWork(): void
    {
        BotSettings::set($this->org, 'sos_channel_id', '11');
        $warned = function (?string $ping, int $rights = 0): bool {
            BotSettings::set($this->org, 'sos_ping', $ping);
            $this->botRights = $rights;
            return str_contains($this->web('GET', '/o/alpha/bot', 'admin', [], ['m' => 'notruf'])->body, 'fehlt auf dem Server das Recht');
        };
        $this->assertSame([false, true, true, false, false, false], [$warned(null), $warned('here'), $warned('21'), $warned('22'), $warned('here', 1 << 17), $warned('21', 1 << 3)]);
    }

    public function testOnePostThenEditsWithoutPing(): void
    {
        BotSettings::set($this->org, 'sos_channel_id', '11');
        BotSettings::set($this->org, 'sos_ping', '21');
        $this->assertSame(['state' => 'posted', 'messageId' => '7001'], $this->state());
        $first = $this->sent[0];
        $this->assertSame('POST', $first['method']);
        $this->assertStringEndsWith('/channels/11/messages', $first['url']);
        $this->assertSame('<@&21> Notruf von Anna: Verletzt, Lorville', $first['body']['content']);
        $this->assertSame(['parse' => [], 'roles' => ['21']], $first['body']['allowed_mentions']);
        $buttons = $first['body']['components'][0]['components'];
        $this->assertSame(['sos:come:' . self::ID, 'https://cockpit.example.test/notruf'], [$buttons[0]['custom_id'], $buttons[1]['url']]);

        // Der Kanal wird gewechselt, die laufende Nachricht bleibt, wo sie ist.
        BotSettings::set($this->org, 'sos_channel_id', '12');
        $this->state(['drill' => true]);
        $this->assertSame(['PATCH', true], [$this->sent[1]['method'], str_ends_with($this->sent[1]['url'], '/channels/11/messages/7001')]);
        $this->assertStringStartsWith('Notruf', $this->sent[1]['body']['content']);
        $this->assertSame(['parse' => []], $this->sent[1]['body']['allowed_mentions']);
        $this->state(['closed' => true]);
        $this->assertSame([], $this->sent[2]['body']['components'], 'beendet: keine Knöpfe mehr');
    }

    public function testNotPostedWhenOff(): void
    {
        $this->assertSame('off', $this->state()['state'], 'kein Kanal');
        BotSettings::set($this->org, 'sos_channel_id', '11');
        BotSettings::set($this->org, 'sos_drills', '0');
        $this->assertSame('off', $this->state(['drill' => true])['state']);
        $this->assertSame('off', $this->state(['closed' => true])['state']);
        $this->assertSame('off', $this->state(['org' => 'unbekannt'])['state']);
        $this->assertSame([], $this->sent);
        BotSettings::set($this->org, 'sos_drills', null);
        BotSettings::set($this->org, 'sos_ping', 'here');
        $this->state(['drill' => true]);
        $this->assertSame(['parse' => []], $this->sent[0]['body']['allowed_mentions'], 'Übungen benachrichtigen niemanden');
    }

    public function testDiscordProblems(): void
    {
        BotSettings::set($this->org, 'sos_channel_id', '11');
        foreach ([[[0, null], 'retry'], [[500, []], 'retry'], [[429, ['retry_after' => 2.4]], 'retry']] as [$answer, $state]) {
            $this->answer = $answer;
            $this->assertSame($state, $this->state()['state']);
        }
        $this->assertSame(3, $this->state()['after']);
        $this->assertNull($this->setting('sos_problem'));
        $this->answer = [403, ['code' => 50013]];
        $this->assertSame('failed', $this->state()['state']);
        $this->assertStringContainsString('nicht schreiben', $this->web('GET', '/o/alpha/bot', 'admin', [], ['m' => 'notruf'])->body);
        $this->answer = null;
        $this->state();
        $this->assertNull($this->setting('sos_problem'), 'es klappt wieder');
        $this->answer = [404, ['code' => 10008]];
        $this->assertSame('gone', $this->state()['state'], 'Nachricht in Discord gelöscht');
        $this->assertNull($this->setting('sos_problem'));
    }

    public function testOnlyTheCockpitAndOnlyKnownFields(): void
    {
        BotSettings::set($this->org, 'sos_channel_id', '11');
        foreach ([null, 'falsch'] as $key) {
            $this->assertSame(401, $this->report([], $key)->status);
        }
        foreach ([['id' => 'x'], ['closed' => 'ja'], ['text' => ''], ['embed' => []], ['embed' => ['title' => 'x', 'color' => 1, 'fields' => [['name' => 'x']]]], ['org' => ['a']]] as $bad) {
            $this->assertSame(422, $this->report($bad)->status, (string) json_encode($bad));
        }
        $this->state(['content' => '@everyone', 'components' => ['x'], 'embed' => ['title' => 'x', 'color' => 1, 'fields' => [], 'image' => ['url' => 'https://boese.example/x.png']]]);
        $this->assertStringNotContainsString('boese', (string) json_encode($this->sent));
        $this->assertStringNotContainsString('everyone', (string) json_encode($this->sent));
        // Ein Notruf gehört für immer zu seiner Orga
        $other = new_id();
        Db::insert('organizations', ['id' => $other, 'slug' => 'beta', 'name' => 'Beta', 'discord_guild_id' => '901', 'created_by_id' => 'x']);
        BotSettings::set($other, 'sos_channel_id', '12');
        $this->assertSame('failed', $this->state(['org' => $other])['state']);
        $this->assertCount(1, $this->sent);
    }

    public function testTestMessage(): void
    {
        $this->web('POST', '/o/alpha/bot/sos/test');
        $this->assertSame([], $this->sent, 'ohne Kanal geht nichts raus');
        BotSettings::set($this->org, 'sos_channel_id', '11');
        $this->web('POST', '/o/alpha/bot/sos/test');
        $this->assertStringContainsString('Notrufe von Alpha', $this->sent[0]['body']['content']);
        $this->assertSame(['parse' => []], $this->sent[0]['body']['allowed_mentions']);
    }
}
