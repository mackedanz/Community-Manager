// Lesezugang (optional): ein kleiner HTTP-Dienst, über den ein anderes Programm (z. B. ein Sprachassistent im
// Heimnetz) die neuen Nachrichten der Textkanäle abholen kann. Nur lesen, nur mit Schlüssel, nur mit
// BOT_LESE_PORT und BOT_LESE_TOKEN; ohne beide startet nichts. Braucht BOT_MESSAGE_CONTENT=1, sonst sind die Texte leer.
import { createServer } from 'node:http';
import { timingSafeEqual, createHash } from 'node:crypto';
import { ChannelType, PermissionFlagsBits, SnowflakeUtil } from 'discord.js';
import { cut } from './text.js';

export const MAX_TAGE = 7;
export const MAX_JE_KANAL = 100;
const LESBAR = [ChannelType.GuildText, ChannelType.GuildAnnouncement];

/** Schlüssel vergleichen, ohne über die Laufzeit etwas zu verraten. */
export function schluesselPasst(header, token) {
  if (typeof header !== 'string' || !token) return false;
  const m = /^Bearer\s+(.+)$/.exec(header.trim());
  if (!m) return false;
  const a = createHash('sha256').update(m[1]).digest();
  const b = createHash('sha256').update(token).digest();
  return timingSafeEqual(a, b);
}

/** Startzeitpunkt aus ?seit= (ISO oder Millisekunden), begrenzt auf MAX_TAGE; ohne Angabe 24 Stunden. */
export function seitAus(wert, jetzt = Date.now()) {
  const grenze = jetzt - MAX_TAGE * 86_400_000;
  let t = jetzt - 86_400_000;
  if (typeof wert === 'string' && wert.trim() !== '') {
    const zahl = /^\d+$/.test(wert.trim()) ? Number(wert.trim()) : Date.parse(wert);
    if (Number.isFinite(zahl)) t = zahl;
  }
  return Math.min(jetzt, Math.max(grenze, t));
}

/** Passt der Kanalname zum Filter? Groß/klein, Bindestriche und Emojis egal ("einsätze" findet "🚀・einsätze"). */
export function kanalPasst(name, filter) {
  if (!filter) return true;
  const n = (s) => String(s).toLowerCase().replace(/[^\p{L}\p{N}]+/gu, '');
  return n(filter) !== '' && n(name).includes(n(filter));
}

/** Text der Embeds (Titel, Beschreibung, Felder), wie ihn Bots für Ankündigungen und Meldungen benutzen. */
export function embedText(embeds = []) {
  return embeds.map((e) => [e.title, e.description, ...(e.fields ?? []).map((f) => `${f.name}: ${f.value}`)]
    .filter((s) => typeof s === 'string' && s.trim() !== '').join(' | ')).filter(Boolean).join(' || ');
}

/** Eine Nachricht für die Ausgabe; null für Systemmeldungen, leere Nachrichten und (ohne mitBots) Bots. */
export function nachrichtAus(m, betreiber = [], { mitBots = false } = {}) {
  if (m.system || (m.author?.bot && !mitBots)) return null;
  const inhalt = (m.cleanContent ?? m.content ?? '').trim();
  const eingebettet = embedText(m.embeds ?? []);
  const text = [inhalt, eingebettet].filter(Boolean).join(' | ');
  const anhaenge = m.attachments?.size ?? 0;
  if (text === '' && anhaenge === 0) return null;
  const erwaehnt = betreiber.some((id) => m.mentions?.users?.has?.(id))
    || (m.mentions?.repliedUser ? betreiber.includes(m.mentions.repliedUser.id) : false);
  return {
    von: m.member?.displayName || m.author?.globalName || m.author?.username || 'unbekannt',
    zeit: new Date(m.createdTimestamp).toISOString(),
    text: cut(text, 1500),
    ...(anhaenge ? { anhaenge } : {}),
    ...(m.author?.bot ? { bot: true } : {}),
    ...(betreiber.includes(m.author?.id) ? { von_betreiber: true } : {}),
    ...(erwaehnt ? { an_betreiber: true } : {}),
  };
}

/** Neue Nachrichten aller lesbaren Textkanäle seit `seit` (ms), optional nur Kanäle, deren Name zum Filter passt. */
export async function neueNachrichten(client, { seit, kanal = '', betreiber = [], mitBots = false }) {
  const after = SnowflakeUtil.generate({ timestamp: seit }).toString();
  const server = [];
  for (const guild of client.guilds.cache.values()) {
    const ich = guild.members.me;
    const kanaele = [];
    const liste = [...guild.channels.cache.values()]
      .filter((c) => LESBAR.includes(c.type) && kanalPasst(c.name, kanal))
      .filter((c) => ich && c.permissionsFor(ich)?.has([PermissionFlagsBits.ViewChannel, PermissionFlagsBits.ReadMessageHistory]))
      .sort((a, b) => a.rawPosition - b.rawPosition);
    for (const c of liste) {
      // Kein Abruf, wenn die letzte Nachricht älter ist als der Startzeitpunkt
      if (c.lastMessageId && BigInt(c.lastMessageId) <= BigInt(after)) continue;
      try {
        const roh = await c.messages.fetch({ after, limit: MAX_JE_KANAL, cache: false });
        const nachrichten = [...roh.values()].sort((a, b) => a.createdTimestamp - b.createdTimestamp)
          .map((m) => nachrichtAus(m, betreiber, { mitBots })).filter(Boolean);
        if (nachrichten.length) kanaele.push({ name: c.name, nachrichten, ...(roh.size >= MAX_JE_KANAL ? { mehr: true } : {}) });
      } catch (err) {
        kanaele.push({ name: c.name, fehler: String(err.code ?? err.message) });
      }
    }
    server.push({ name: guild.name, kanaele });
  }
  return { seit: new Date(seit).toISOString(), bis: new Date().toISOString(), server };
}

/** Startet den Lesezugang, wenn Port und Schlüssel gesetzt sind. Gibt { stop } zurück. */
export function startLesezugang(client, { config, log }) {
  const lese = config.lesezugang;
  if (!lese) return { stop() {} };
  let laeuft = false;
  const http = createServer(async (req, res) => {
    const senden = (status, obj) => {
      res.writeHead(status, { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store' });
      res.end(JSON.stringify(obj));
    };
    const url = new URL(req.url, 'http://lesezugang');
    if (req.method !== 'GET' || url.pathname !== '/lesen/neu') return senden(404, { fehler: 'unbekannt' });
    if (!schluesselPasst(req.headers.authorization, lese.token)) return senden(401, { fehler: 'Schlüssel fehlt oder falsch' });
    if (!client.isReady()) return senden(503, { fehler: 'Bot ist noch nicht mit Discord verbunden' });
    if (laeuft) return senden(429, { fehler: 'Ein Abruf läuft schon' });
    laeuft = true;
    try {
      const daten = await neueNachrichten(client, {
        seit: seitAus(url.searchParams.get('seit') ?? ''),
        kanal: cut(url.searchParams.get('kanal') ?? '', 100),
        betreiber: config.serverAdminIds,
        // ?bots=1: auch Nachrichten von Bots (Ankündigungen, Twitch, Moderation), Text aus den Embeds
        mitBots: url.searchParams.get('bots') === '1',
      });
      if (!config.messageContent) daten.hinweis = 'BOT_MESSAGE_CONTENT ist aus, die Texte fremder Nachrichten sind leer.';
      senden(200, daten);
    } catch (err) {
      log.error('Lesezugang: Abruf fehlgeschlagen', err);
      senden(500, { fehler: 'Abruf fehlgeschlagen' });
    } finally {
      laeuft = false;
    }
  });
  http.requestTimeout = 60_000;
  http.listen(lese.port, '0.0.0.0', () => log.info(`Lesezugang auf Port ${lese.port} (nur GET /lesen/neu mit Schlüssel)`));
  http.on('error', (err) => log.error('Lesezugang konnte nicht starten', err));
  return { stop() { http.close(); } };
}
