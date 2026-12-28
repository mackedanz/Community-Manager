import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { componentOwners } from '../src/commands/index.js';
import { answerText, handleComponent, handles } from '../src/commands/notruf.js';
import { readConfig } from '../src/config.js';

const SOS = '11111111-2222-4333-8444-555555555555';
const SECRET = 'cockpit-schluessel-nur-fuer-tests-0123456789';
const org = { id: 'org1', name: 'Alpha', member_role_ids: '111111111111111111' };

/** Datenbank mit den drei Abfragen, die der Knopf braucht. */
const pool = ({ sosOrg = 'org1', user = { id: 'cm1', name: 'Anna' } } = {}) => ({
  query: async (sql) => [sql.includes('FROM organizations') ? [org] : sql.includes('FROM cockpit_sos') ? (sosOrg ? [{ org_id: sosOrg }] : []) : user ? [user] : []],
});
function press({ roles = ['111111111111111111'], customId = `sos:come:${SOS}` } = {}) {
  const out = [];
  return {
    out, customId, guildId: '900', user: { id: '700000000000000001' },
    memberPermissions: { has: () => false }, member: { roles, permissions: '0' }, guild: { ownerId: 'x' },
    deferReply: async (o) => { out.push({ deferred: o.flags }); }, editReply: async (o) => { out.push(o); },
  };
}
async function cockpit(status, body) {
  const seen = [];
  const server = createServer(async (req, res) => {
    let b = ''; for await (const c of req) b += c;
    seen.push({ url: req.url, auth: req.headers.authorization, body: JSON.parse(b) });
    res.writeHead(status, { 'content-type': 'application/json' }).end(JSON.stringify(body));
  });
  await new Promise((ok) => server.listen(0, '127.0.0.1', ok));
  return { seen, url: `http://localhost:${server.address().port}`, stop: () => { server.close(); server.closeAllConnections(); } };
}
const config = (url) => ({ appUrl: 'https://cm.example', cockpit: url ? { url, secret: SECRET } : null });

test('der Knopf ist angeschlossen', () => {
  assert.equal(componentOwners.filter((m) => m.handles(`sos:come:${SOS}`)).length, 1);
  assert.equal(handles('evt:list'), false);
});

test('meldet die Person mit Konto und Orga ans Cockpit und antwortet nur ihr', async () => {
  const c = await cockpit(200, { result: 'lead' });
  const i = press();
  await handleComponent(i, { pool: pool(), config: config(c.url) });
  c.stop();
  assert.deepEqual(c.seen, [{ url: '/api/manager/sos/come', auth: `Bearer ${SECRET}`, body: { sos: SOS, org: 'org1', user: 'cm1' } }]);
  assert.equal(i.out[0].deferred, 64);
  assert.match(i.out[1].content, /führst den Einsatz/);
  assert.deepEqual(i.out[1].allowedMentions, { parse: [] });
});

test('fragt das Cockpit gar nicht erst ohne Mitgliedschaft, Konto oder passenden Notruf', async () => {
  const c = await cockpit(200, { result: 'lead' });
  const say = async (p, db) => { const i = press(p); await handleComponent(i, { pool: pool(db), config: config(c.url) }); return i.out.at(-1)?.content; };
  assert.match(await say({ roles: [] }), /nur Mitglieder/);
  assert.match(await say({}, { user: null }), /https:\/\/cm\.example/);
  assert.match(await say({}, { sosOrg: 'org2' }), /gibt es nicht mehr/);
  assert.match(await say({}, { sosOrg: null }), /gibt es nicht mehr/);
  assert.equal(await say({ customId: 'sos:come:../../x' }), undefined);
  c.stop();
  assert.equal(c.seen.length, 0);
  const i = press();
  await handleComponent(i, { pool: pool(), config: config(null) });
  assert.match(i.out.at(-1).content, /nicht eingerichtet/);
});

test('Störungen ergeben einen Hinweis, nie eine falsche Zusage', async () => {
  for (const [status, body] of [[502, {}], [401, {}], [200, {}], [200, { result: 'neu' }]]) {
    const c = await cockpit(status, body);
    const i = press();
    await handleComponent(i, { pool: pool(), config: config(c.url), log: { warn() {} } });
    c.stop();
    assert.match(i.out.at(-1).content, /direkt dort/);
  }
  assert.match(answerText('crew', { appUrl: '', cockpitUrl: 'https://c.example' }), /https:\/\/c\.example\/notruf/);
});

test('Verbindung nur mit https und langem Schlüssel', () => {
  const base = { DISCORD_BOT_TOKEN: 't', AUTH_DISCORD_ID: '1', DB_HOST: 'd', DB_USER: 'u', DB_PASSWORD: 'p' };
  const read = (url, secret = SECRET) => readConfig({ ...base, COCKPIT_URL: url, COCKPIT_SECRET: secret }).cockpit;
  assert.deepEqual(read('https://c.example/'), { url: 'https://c.example', secret: SECRET });
  assert.ok(read('http://localhost:8800'));
  assert.equal(read('http://c.example'), null);
  assert.equal(read('https://c.example', 'kurz'), null);
  assert.equal(readConfig(base).cockpit, null);
});
