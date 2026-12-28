<?php

declare(strict_types=1);

namespace Hangar;

/**
 * Notrufe aus dem Tactical Cockpit im Discord-Kanal der Orga, gepostet vom Bot. Das Cockpit liefert den fertigen Text,
 * Kanal, Erwähnung und Knöpfe bestimmt nur der Manager. Den Knopf „Ich komme“ bedient BOT/src/commands/notruf.js.
 */
final class CockpitSos
{
    public const NEEDS = '„Kanal ansehen“, „Nachrichten senden“ und „Links einbetten“';
    private const UUID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/';
    private const KEEP_DAYS = 30;
    /** Discord-Recht „@everyone, @here und alle Rollen erwähnen“ */
    public const MENTION_BIT = 17;

    /**
     * Prüft die Meldung und baut daraus nur bekannte Felder nach. null = unbrauchbar.
     * @param mixed $in
     * @return ?array{org:string,id:string,closed:bool,drill:bool,text:string,embed:array<string,mixed>}
     */
    public static function parse(mixed $in): ?array
    {
        $text = static fn (mixed $v, int $max): bool => is_string($v) && $v !== '' && mb_strlen($v) <= $max;
        $e = is_array($in) ? ($in['embed'] ?? null) : null;
        if (!is_array($e) || !$text($in['org'] ?? null, 32) || !is_string($in['id'] ?? null) || preg_match(self::UUID, $in['id']) !== 1
            || !is_bool($in['closed'] ?? null) || !is_bool($in['drill'] ?? null) || !$text($in['text'] ?? null, 1000)
            || !$text($e['title'] ?? null, 256) || !is_int($e['color'] ?? null) || $e['color'] < 0 || $e['color'] > 0xffffff
            || (isset($e['description']) && !$text($e['description'], 2000)) || !is_array($e['fields'] ?? null) || count($e['fields']) > 10
            || (isset($e['timestamp']) && (!is_string($e['timestamp']) || preg_match('/^\d{4}-\d\d-\d\dT[\d:.]{8,16}Z$/', $e['timestamp']) !== 1))) {
            return null;
        }
        $fields = [];
        foreach ($e['fields'] as $f) {
            if (!is_array($f) || !$text($f['name'] ?? null, 256) || !$text($f['value'] ?? null, 1024)) {
                return null;
            }
            $fields[] = ['name' => $f['name'], 'value' => $f['value'], 'inline' => ($f['inline'] ?? false) === true];
        }
        $embed = ['title' => $e['title'], 'color' => $e['color'], 'fields' => $fields] + array_intersect_key($e, ['description' => 1, 'timestamp' => 1]);
        return ['org' => $in['org'], 'id' => $in['id'], 'closed' => $in['closed'], 'drill' => $in['drill'], 'text' => $in['text'], 'embed' => $embed];
    }

    /**
     * Postet einen neuen Notruf oder passt die vorhandene Nachricht an.
     * state: posted | off (kein Kanal gewählt) | failed (Discord lehnt ab) | gone (Nachricht wurde in Discord gelöscht) | retry (später noch einmal)
     * @param array{org:string,id:string,closed:bool,drill:bool,text:string,embed:array<string,mixed>} $in
     * @return array{state:string,messageId?:string,after?:int}
     */
    public static function deliver(array $in): array
    {
        $org = Db::one('SELECT id FROM organizations WHERE id = ?', [$in['org']]);
        if ($org === null || !DiscordBot::configured()) {
            return ['state' => 'off'];
        }
        // Kommt dieselbe Meldung nach einer Zeitüberschreitung noch einmal, während die erste noch läuft, darf keine zweite Nachricht entstehen.
        $lock = 'cockpit_sos:' . $in['id'];
        if ((int) Db::val('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            return ['state' => 'retry', 'after' => 5];
        }
        try {
            return self::send($in);
        } finally {
            Db::val('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /** @param array{org:string,id:string,closed:bool,drill:bool,text:string,embed:array<string,mixed>} $in @return array{state:string,messageId?:string,after?:int} */
    private static function send(array $in): array
    {
        $sent = Db::one('SELECT org_id, channel_id, message_id FROM cockpit_sos WHERE sos_id = ?', [$in['id']]);
        if ($sent !== null && $sent['org_id'] !== $in['org']) {
            return ['state' => 'failed'];
        }
        $all = BotSettings::all($in['org']);
        $channel = $sent['channel_id'] ?? $all[BotSettings::SOS_CHANNEL] ?? null;
        if ($channel === null || ($sent === null && ($in['closed'] || ($in['drill'] && !BotSettings::sosDrills($all))))) {
            return ['state' => 'off'];
        }
        [$mention, $allowed] = $sent === null && !$in['drill'] ? self::ping($all) : ['', ['parse' => []]];
        $payload = [
            'content' => $mention . $in['text'], 'allowed_mentions' => $allowed,
            'embeds' => [$in['embed']], 'components' => $in['closed'] ? [] : self::buttons($in['id']),
        ];
        try {
            $res = DiscordBot::writeMessage($channel, $sent['message_id'] ?? null, $payload);
        } catch (DiscordUnavailableError) {
            return ['state' => 'retry', 'after' => 10];
        }
        $body = json_decode($res['body'], true);
        if ($res['status'] >= 200 && $res['status'] < 300 && !empty($body['id'])) {
            if ($sent === null) {
                Db::insert('cockpit_sos', ['sos_id' => $in['id'], 'org_id' => $in['org'], 'channel_id' => $channel, 'message_id' => (string) $body['id'], 'created_at' => Time::nowDb()]);
                Db::run('DELETE FROM cockpit_sos WHERE created_at < ?', [Time::db(Time::now()->modify('-' . self::KEEP_DAYS . ' days'))]);
            }
            if (isset($all[BotSettings::SOS_PROBLEM])) {
                BotSettings::set($in['org'], BotSettings::SOS_PROBLEM, null);
            }
            return ['state' => 'posted', 'messageId' => (string) $body['id']];
        }
        if ($res['status'] === 429) {
            return ['state' => 'retry', 'after' => max(1, min(3600, (int) ceil((float) ($body['retry_after'] ?? 5))))];
        }
        if ($res['status'] >= 500) {
            return ['state' => 'retry', 'after' => 10];
        }
        // 10008: Nur die Nachricht fehlt, der Kanal ist in Ordnung.
        if ($sent !== null && $res['status'] === 404 && ($body['code'] ?? 0) === 10008) {
            return ['state' => 'gone'];
        }
        BotSettings::set($in['org'], BotSettings::SOS_PROBLEM, match ($res['status']) {
            401 => 'Discord lehnt den Zugang des Bots ab.',
            403 => 'Der Bot darf im gewählten Kanal nicht schreiben. Er braucht dort ' . self::NEEDS . '.',
            404 => 'Den gewählten Kanal gibt es in Discord nicht mehr.',
            default => "Discord hat die Meldung abgelehnt (Status {$res['status']}).",
        });
        return ['state' => 'failed'];
    }

    /** @param array<string,string> $all @return array{0:string,1:array<string,mixed>} Text davor und was Discord erwähnen darf */
    private static function ping(array $all): array
    {
        $to = $all[BotSettings::SOS_PING] ?? '';
        return match (true) {
            $to === 'here' => ['@here ', ['parse' => ['everyone']]],
            $to !== '' => ["<@&$to> ", ['parse' => [], 'roles' => [$to]]],
            default => ['', ['parse' => []]],
        };
    }

    /** @return list<array<string,mixed>> */
    private static function buttons(string $id): array
    {
        $row = [['type' => 2, 'style' => 3, 'label' => 'Ich komme', 'custom_id' => "sos:come:$id"]];
        $url = (string) CockpitLink::url();
        // Ein Link auf „localhost“ würde anderen nichts nützen
        if (str_starts_with($url, 'https://')) {
            $row[] = ['type' => 2, 'style' => 5, 'label' => 'Im Cockpit öffnen', 'url' => $url . '/notruf'];
        }
        return [['type' => 1, 'components' => $row]];
    }

    /** Testmeldung ohne Erwähnung und ohne Knopf. @throws OrgError|DiscordAuthError|DiscordUnavailableError */
    public static function test(string $orgId, string $orgName): void
    {
        $channel = BotSettings::all($orgId)[BotSettings::SOS_CHANNEL] ?? null;
        if ($channel === null) {
            throw new OrgError('Wähle zuerst einen Kanal aus und speichere.');
        }
        DiscordBot::sendMessage($channel, ['content' => "Test aus dem Community-Manager: Notrufe von $orgName erscheinen hier.", 'allowed_mentions' => ['parse' => []]]);
        BotSettings::set($orgId, BotSettings::SOS_PROBLEM, null);
    }

    /**
     * Kann die eingestellte Erwähnung wirken? Discord lässt sie sonst stumm weg. null = ja oder nicht zu ermitteln.
     * @param array<string,string> $all
     */
    public static function pingProblem(array $all, string $guild): ?string
    {
        $to = $all[BotSettings::SOS_PING] ?? '';
        if ($to === '' || $guild === '' || !DiscordBot::configured()) {
            return null;
        }
        try {
            $roles = DiscordBot::roleDetails($guild);
            $can = DiscordBot::botPermissions($guild, $roles);
        } catch (DiscordAuthError | DiscordUnavailableError) {
            return null;
        }
        $open = array_filter($roles, static fn (array $r): bool => $r['id'] === $to && $r['mentionable']) !== [];
        if ($can === null || $can === -1 || ($can & (1 << self::MENTION_BIT)) !== 0 || $open) {
            return null;
        }
        return 'Dem Bot fehlt auf dem Server das Recht „@everyone, @here und alle Rollen erwähnen“. Ohne das Recht erscheint der Notruf zwar, aber es bekommt niemand eine Benachrichtigung.'
            . ($to === 'here' ? '' : ' Alternativ kannst du die Rolle in Discord für alle erwähnbar machen.');
    }
}
