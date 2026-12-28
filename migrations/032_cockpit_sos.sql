-- Notrufe aus dem Tactical Cockpit: welche Discord-Nachricht zu welchem Notruf gehört. So wird sie angepasst statt neu gepostet,
-- und der Bot weiß beim Knopf „Ich komme“, zu welcher Orga der Notruf gehört.
CREATE TABLE cockpit_sos (
    sos_id     CHAR(36)    NOT NULL PRIMARY KEY,
    org_id     VARCHAR(32) NOT NULL,
    channel_id VARCHAR(25) NOT NULL,
    message_id VARCHAR(25) NOT NULL,
    created_at DATETIME    NOT NULL,
    KEY idx_cockpit_sos_created (created_at),
    CONSTRAINT fk_cockpit_sos_org FOREIGN KEY (org_id) REFERENCES organizations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
