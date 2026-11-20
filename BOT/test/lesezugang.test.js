import { test } from 'node:test';
import assert from 'node:assert/strict';
import { kanalPasst, MAX_TAGE, nachrichtAus, schluesselPasst, seitAus } from '../src/lib/lesezugang.js';
import { readConfig, ConfigError } from '../src/config.js';

const TOKEN = 'a'.repeat(40);
const basis = { DISCORD_BOT_TOKEN: 't', AUTH_DISCORD_ID: '1', DB_HOST: 'db', DB_USER: 'u', DB_PASSWORD: 'p' };

test('Lesezugang: Schlüssel nur als Bearer und genau passend', () => {
  assert.ok(schluesselPasst(`Bearer ${TOKEN}`, TOKEN));
  assert.ok(!schluesselPasst(`Bearer ${TOKEN}x`, TOKEN));
  assert.ok(!schluesselPasst(TOKEN, TOKEN));
  assert.ok(!schluesselPasst(undefined, TOKEN));
  assert.ok(!schluesselPasst(`Bearer ${TOKEN}`, null));
});

test('Lesezugang: Startzeit begrenzt auf sieben Tage, Standard 24 Stunden', () => {
  const jetzt = Date.parse('2026-11-20T12:00:00Z');
  assert.equal(seitAus('', jetzt), jetzt - 86_400_000);
  assert.equal(seitAus('2026-11-20T10:00:00Z', jetzt), Date.parse('2026-11-20T10:00:00Z'));
  assert.equal(seitAus(String(jetzt - 3_600_000), jetzt), jetzt - 3_600_000);
  assert.equal(seitAus('2026-01-01T00:00:00Z', jetzt), jetzt - MAX_TAGE * 86_400_000);
  assert.equal(seitAus('2027-01-01T00:00:00Z', jetzt), jetzt);
  assert.equal(seitAus('Quatsch', jetzt), jetzt - 86_400_000);
});

test('Lesezugang: Kanalfilter ohne Emojis, Striche und Groß/klein', () => {
  assert.ok(kanalPasst('🚀・einsätze', 'Einsätze'));
  assert.ok(kanalPasst('allgemein-chat', 'allgemein chat'));
  assert.ok(kanalPasst('beliebig', ''));
  assert.ok(!kanalPasst('recruiting', 'einsätze'));
  assert.ok(!kanalPasst('recruiting', '🚀'));
});

test('Lesezugang: Nachrichten ohne Bots und leere, mit Hinweis auf Erwähnung des Betreibers', () => {
  const users = (ids) => ({ has: (id) => ids.includes(id) });
  const m = (x) => ({ author: { id: '5', username: 'max' }, member: { displayName: 'Max' }, createdTimestamp: 0,
    cleanContent: 'Hallo @Michael', attachments: { size: 0 }, mentions: { users: users([]) }, ...x });
  assert.deepEqual(nachrichtAus(m({}), ['9']), { von: 'Max', zeit: '1970-01-01T00:00:00.000Z', text: 'Hallo @Michael' });
  assert.equal(nachrichtAus(m({ mentions: { users: users(['9']) } }), ['9']).an_betreiber, true);
  assert.equal(nachrichtAus(m({ mentions: { users: users([]), repliedUser: { id: '9' } } }), ['9']).an_betreiber, true);
  assert.equal(nachrichtAus(m({ author: { id: '6', bot: true } }), ['9']), null);
  assert.equal(nachrichtAus(m({ system: true }), ['9']), null);
  assert.equal(nachrichtAus(m({ cleanContent: '  ' }), ['9']), null);
  assert.equal(nachrichtAus(m({ cleanContent: '', attachments: { size: 2 } }), ['9']).anhaenge, 2);
  assert.equal(nachrichtAus(m({ cleanContent: 'x'.repeat(3000) }), []).text.length, 1500);
});

test('Lesezugang: Einstellungen nur mit Port und langem Schlüssel', () => {
  assert.equal(readConfig(basis).lesezugang, null);
  assert.deepEqual(readConfig({ ...basis, BOT_LESE_PORT: '8183', BOT_LESE_TOKEN: TOKEN }).lesezugang, { port: 8183, token: TOKEN });
  assert.throws(() => readConfig({ ...basis, BOT_LESE_PORT: '8183', BOT_LESE_TOKEN: 'kurz' }), ConfigError);
  assert.throws(() => readConfig({ ...basis, BOT_LESE_PORT: 'abc', BOT_LESE_TOKEN: TOKEN }), ConfigError);
});
