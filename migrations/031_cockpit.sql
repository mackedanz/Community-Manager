-- Verbindung zum Tactical Cockpit: Einmal-Codes für die Anmeldung dort. Gespeichert wird nur der Prüfwert, gültig eine Minute.
CREATE TABLE cockpit_codes (
    code_hash  CHAR(64)    NOT NULL PRIMARY KEY,
    user_id    VARCHAR(32) NOT NULL,
    challenge  CHAR(43)    NOT NULL,
    expires_at DATETIME    NOT NULL,
    KEY idx_cockpit_codes_expires (expires_at),
    CONSTRAINT fk_cockpit_codes_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
