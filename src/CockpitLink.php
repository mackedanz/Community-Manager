<?php

declare(strict_types=1);

namespace Hangar;

use Hangar\Http\Request;
use Hangar\Http\Response;

/**
 * Verbindung zum Tactical Cockpit (Karte, Notruf, Live-Daten). Der Manager ist die einzige Quelle für Konten, Orgas und
 * Rollen: Das Cockpit meldet Personen über ihn an und fragt regelmäßig nach, ob sie noch dazugehören.
 *
 * Eingeschaltet mit COCKPIT_URL und COCKPIT_SECRET. Ohne beide gibt es keine dieser Adressen.
 * Anmeldung: Das Cockpit schickt den Browser mit state und challenge (SHA-256 eines Geheimnisses, PKCE) hierher. Zurück
 * geht ein Einmal-Code, den nur der Cockpit-Server mit seinem Schlüssel und dem Geheimnis einlösen kann.
 */
final class CockpitLink
{
    /** Merkt den begonnenen Vorgang, während sich jemand erst noch mit Discord anmeldet. */
    public const COOKIE = 'ch_cockpit';
    public const MIN_SECRET_LENGTH = 32;
    public const MAX_USERS = 200;
    /** So viele Personen werden je Anfrage höchstens bei Discord nachgeprüft, damit die Antwort schnell bleibt. */
    private const MAX_CHECKS = 5;
    private const CODE_SECONDS = 60;
    private const TOKEN = '/^[A-Za-z0-9_-]{43}$/';

    /** Adresse des Cockpits ohne Schrägstrich am Ende, oder null, wenn die Verbindung aus ist. */
    public static function url(): ?string
    {
        $url = rtrim((string) Env::get('COCKPIT_URL', ''), '/');
        $local = preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?$#', $url) === 1;
        $https = preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $url) === 1;
        return ($https || $local) && strlen((string) Env::get('COCKPIT_SECRET', '')) >= self::MIN_SECRET_LENGTH ? $url : null;
    }

    // --- Browser -----------------------------------------------------------------------------

    public static function start(Request $req): Response
    {
        $url = self::url();
        if ($url === null) {
            return Response::notFound();
        }
        $state = (string) $req->query('state', '');
        $challenge = (string) $req->query('challenge', '');
        if (!preg_match(self::TOKEN, $state) || !preg_match(self::TOKEN, $challenge)) {
            return Response::text('Dieser Link ist unvollständig. Bitte starte die Anmeldung im Cockpit noch einmal.', 400);
        }
        $viewer = Auth::viewer($req);
        if ($viewer === null) {
            return Response::redirect('/login', 302)->withCookie(self::COOKIE, "$state.$challenge", Auth::cookieOptions(time() + 600));
        }
        $code = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        Db::run('DELETE FROM cockpit_codes WHERE expires_at < ?', [Time::nowDb()]);
        Db::insert('cockpit_codes', [
            'code_hash' => hash('sha256', $code),
            'user_id' => $viewer->id,
            'challenge' => $challenge,
            'expires_at' => gmdate('Y-m-d H:i:s', Time::now()->getTimestamp() + self::CODE_SECONDS),
        ]);
        // Das Ziel ist fest eingestellt und kommt nie aus der Anfrage.
        return self::forget(Response::redirect($url . '/api/auth/manager/callback?' . http_build_query(['code' => $code, 'state' => $state]), 302))
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    /** Wohin nach der Anmeldung: zurück zum begonnenen Cockpit-Vorgang, sonst zur Startseite. */
    public static function afterLogin(Request $req): string
    {
        $parts = explode('.', (string) ($req->cookies[self::COOKIE] ?? ''));
        if (self::url() === null || count($parts) !== 2 || !preg_match(self::TOKEN, $parts[0]) || !preg_match(self::TOKEN, $parts[1])) {
            return '/';
        }
        return '/cockpit/anmelden?' . http_build_query(['state' => $parts[0], 'challenge' => $parts[1]]);
    }

    private static function forget(Response $r): Response
    {
        return $r->withCookie(self::COOKIE, '', Auth::cookieOptions(time() - 3600));
    }

    // --- Server zu Server --------------------------------------------------------------------

    private static function denied(Request $req): ?Response
    {
        if (self::url() === null) {
            return Response::json(['error' => 'Nicht gefunden.'], 404);
        }
        $sent = $req->bearerToken() ?? '';
        if ($sent === '' || !hash_equals(hash('sha256', (string) Env::get('COCKPIT_SECRET')), hash('sha256', $sent))) {
            return Response::json(['error' => 'Nicht berechtigt.'], 401);
        }
        return $req->isJson() ? null : Response::json(['error' => 'Content-Type muss application/json sein.'], 415);
    }

    /** Löst einen Einmal-Code ein. */
    public static function token(Request $req): Response
    {
        if (($no = self::denied($req)) !== null) {
            return $no;
        }
        $in = $req->json();
        $code = is_array($in) && is_string($in['code'] ?? null) ? $in['code'] : '';
        $verifier = is_array($in) && is_string($in['verifier'] ?? null) ? $in['verifier'] : '';
        $hash = hash('sha256', $code);
        $row = Db::one('SELECT user_id, challenge, expires_at FROM cockpit_codes WHERE code_hash = ?', [$hash]);
        // Löschen entscheidet: Von zwei gleichzeitigen Einlösungen trifft nur eine die Zeile. Auch ein Fehlversuch verbraucht den Code.
        if ($row === null || Db::exec('DELETE FROM cockpit_codes WHERE code_hash = ?', [$hash]) !== 1) {
            return Response::json(['error' => 'Code ungültig.'], 400);
        }
        $given = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if ($row['expires_at'] < Time::nowDb() || !hash_equals($row['challenge'], $given)) {
            return Response::json(['error' => 'Code ungültig.'], 400);
        }
        $user = self::state((string) $row['user_id']);
        return $user['state'] === 'ok' ? Response::json(['user' => $user]) : Response::json(['error' => 'Kein Zugang.'], 403);
    }

    /** Aktueller Stand mehrerer Personen. Das Cockpit fragt damit jede Minute nach. */
    public static function users(Request $req): Response
    {
        if (($no = self::denied($req)) !== null) {
            return $no;
        }
        $in = $req->json();
        $ids = is_array($in) && is_array($in['ids'] ?? null) ? array_values($in['ids']) : null;
        if ($ids === null || count($ids) > self::MAX_USERS || array_filter($ids, static fn ($i): bool => !is_string($i) || strlen($i) > 32) !== []) {
            return Response::json(['error' => 'Ungültige Anfrage.'], 422);
        }
        $checks = self::MAX_CHECKS;
        $users = [];
        foreach ($ids as $id) {
            $users[] = self::state($id, $checks);
        }
        return Response::json(['users' => $users]);
    }

    /** Notruf in den Discord-Kanal der Orga bringen oder die Nachricht dort anpassen. */
    public static function sos(Request $req): Response
    {
        if (($no = self::denied($req)) !== null) {
            return $no;
        }
        $in = CockpitSos::parse($req->json());
        return $in === null ? Response::json(['error' => 'Ungültige Anfrage.'], 422) : Response::json(CockpitSos::deliver($in));
    }

    /**
     * Was das Cockpit über eine Person wissen muss, mehr nicht.
     * state: ok | blocked (darf sich nicht anmelden) | gone (Konto gelöscht)
     * @return array<string,mixed>
     */
    public static function state(string $userId, int &$checks = 1): array
    {
        $user = Db::one('SELECT * FROM users WHERE id = ?', [$userId]);
        if ($user === null) {
            return ['id' => $userId, 'state' => 'gone'];
        }
        if ($user['discord_id'] === null || !Onboarding::mayLogin($user['discord_id'])) {
            return ['id' => $userId, 'state' => 'blocked'];
        }
        // Wer nur das Cockpit benutzt, ruft hier nie eine Seite auf. Die tägliche Prüfung bei Discord läuft deshalb auch hier.
        if ($checks > 0 && Orgs::needsCheck(Time::parse($user['membership_checked_at']))) {
            $checks--;
            Orgs::syncMemberships($userId);
        }
        // Der Bot pflegt die Zugangsliste bei jeder Rollenänderung, die Mitgliedschaft hier wird nur täglich geprüft. Ist die Liste
        // neuer und die Person steht nicht mehr darauf, zählt die Liste. Server-Admins brauchen keine Rolle und stehen evtl. nicht drauf.
        $orgs = Db::all(
            "SELECT o.id, o.slug, o.name, m.nick, m.role, m.can_plan,
                    EXISTS (SELECT 1 FROM bot_settings b WHERE b.org_id = o.id AND b.name = '" . BotSettings::SOS_CHANNEL . "') AS sos
               FROM org_memberships m JOIN organizations o ON o.id = m.org_id
              WHERE m.user_id = ?
                AND ((m.role = 'ADMIN' AND m.admin_via_role = 0) OR o.member_role_ids IS NULL OR o.allowlist_synced_at IS NULL OR o.allowlist_synced_at <= m.verified_at
                     OR EXISTS (SELECT 1 FROM org_allowed_members a WHERE a.org_id = o.id AND a.discord_id = ?))
              ORDER BY o.name",
            [$userId, $user['discord_id']],
        );
        return [
            'id' => $userId,
            'state' => 'ok',
            'discordId' => $user['discord_id'],
            'name' => $user['name'],
            'orgs' => array_map(static fn (array $o): array => [
                'id' => $o['id'], 'slug' => $o['slug'], 'name' => $o['name'], 'nick' => $o['nick'],
                'admin' => $o['role'] === 'ADMIN', 'plan' => $o['role'] === 'ADMIN' || (bool) $o['can_plan'],
                'sos' => (bool) $o['sos'], // Notrufe erscheinen in einem Discord-Kanal
            ], $orgs),
        ];
    }
}
