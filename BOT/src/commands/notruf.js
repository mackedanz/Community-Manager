// Knopf „Ich komme“ unter Notrufen aus dem Tactical Cockpit (kein eigener Slash-Befehl). Die Nachricht postet und ändert die
// Web-App (src/CockpitSos.php). Hier wird nur weitergegeben, wer kommt; ob die Person darf, entscheidet das Cockpit.
import { MessageFlags } from 'discord.js';
import { one } from '../db.js';
import { memberContext, userByDiscordId } from '../lib/access.js';

const ID = /^sos:come:([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/;
const TIMEOUT_MS = 20_000;

export function handles(customId) {
  return customId.startsWith('sos:come:');
}

/** Antworttext zum Ergebnis des Cockpits. */
export function answerText(result, { appUrl, cockpitUrl }) {
  const open = cockpitUrl.startsWith('https:') ? ` Alles Weitere im Cockpit: ${cockpitUrl}/notruf` : ' Alles Weitere steht im Cockpit unter „Notruf“.';
  switch (result) {
    case 'lead': return `Danke! Du bist die erste Person und führst den Einsatz.${open}`;
    case 'crew': return `Danke! Du bist jetzt im Rettungsteam.${open}`;
    case 'already': return `Du bist schon im Rettungsteam.${open}`;
    case 'own': return 'Das ist dein eigener Notruf. Ist er erledigt, beende ihn im Cockpit.';
    case 'closed': return 'Dieser Einsatz ist schon beendet.';
    case 'gone': return 'Diesen Notruf gibt es nicht mehr.';
    case 'forbidden': return `Das Cockpit kennt dich in dieser Orga noch nicht. Öffne einmal ${appUrl} und drück danach noch einmal.`;
    default: return 'Das Cockpit hat nicht wie erwartet geantwortet. Bitte melde dich direkt dort zum Einsatz.';
  }
}

/** @returns {Promise<string>} Ergebnis, 'error' bei jeder Störung */
export async function come(cockpit, body, { log, request = fetch } = {}) {
  try {
    // „localhost“ versucht unter Windows zuerst IPv6 und wartet dabei lange
    const res = await request(`${cockpit.url.replace('//localhost', '//127.0.0.1')}/api/manager/sos/come`, {
      method: 'POST', redirect: 'error', signal: AbortSignal.timeout(TIMEOUT_MS),
      headers: { 'content-type': 'application/json', authorization: `Bearer ${cockpit.secret}` },
      body: JSON.stringify(body),
    });
    if (!res.ok) throw new Error(`Status ${res.status}`);
    return String((await res.json()).result);
  } catch (err) {
    log?.warn(`„Ich komme“ nicht ans Cockpit gemeldet: ${err.message}`);
    return 'error';
  }
}

export async function handleComponent(interaction, { pool, config, log, request }) {
  const sos = ID.exec(interaction.customId)?.[1];
  if (!sos) return;
  await interaction.deferReply({ flags: MessageFlags.Ephemeral });
  const reply = (content) => interaction.editReply({ content, allowedMentions: { parse: [] } });
  const { org, refusal } = await memberContext(interaction, pool, 'Das können nur Mitglieder der Orga.');
  if (refusal) return void await reply(refusal);
  if (!config.cockpit) return void await reply('Die Verbindung zum Cockpit ist gerade nicht eingerichtet.');
  // Der Notruf muss zu der Orga gehören, auf deren Server der Knopf gedrückt wurde
  const row = await one(pool, 'SELECT org_id FROM cockpit_sos WHERE sos_id = ?', [sos]);
  if (row?.org_id !== org.id) return void await reply('Diesen Notruf gibt es nicht mehr.');
  const user = await userByDiscordId(pool, interaction.user.id);
  if (user === null) return void await reply(`Melde dich einmal auf ${config.appUrl} an. Danach klappt es auch hier.`);
  const result = await come(config.cockpit, { sos, org: org.id, user: user.id }, { log, request });
  await reply(answerText(result, { appUrl: config.appUrl, cockpitUrl: config.cockpit.url }));
}
