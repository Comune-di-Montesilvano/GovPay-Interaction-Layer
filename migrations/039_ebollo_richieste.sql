-- Migration 039: ebollo_richieste
-- Date: 2026-12-15
--
-- Marche da bollo @e.bollo 2.0 (pagopa-mbd-service v2): la posizione debitoria la crea pagoPA,
-- non GovPay. Una riga per richiesta (un documento = una marca = un NAV).
--
-- public_token_hash : sha256 (hex) del token casuale del link pubblico di esito/ricevuta; il
--                     token in chiaro esiste solo negli URL di ritorno inviati a pagoPA.
-- cf_sessione       : CF dell'utente loggato che ha creato la richiesta (NULL = anonima).
-- stato             : CREATA (riga scritta, API non ancora risposta) -> IN_ATTESA (NAV creato)
--                     -> PAGATA (ricevuta ottenuta) | SCADUTA (validita' locale superata, il NAV
--                     resta pagabile lato pagoPA) | ERRORE.
-- errore            : solo status HTTP + title ProblemJson, mai corpi o dati del pagatore.
-- email/nominativo/ricevuta azzerati dalla retention del lavoro `ebollo`.
CREATE TABLE IF NOT EXISTS ebollo_richieste (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  public_token_hash CHAR(64) NOT NULL,
  id_dominio VARCHAR(35) NOT NULL,
  nav VARCHAR(18) NULL,
  tipo_soggetto CHAR(1) NOT NULL,
  cf_debitore VARCHAR(35) NOT NULL,
  cf_sessione VARCHAR(35) NULL,
  nominativo VARCHAR(140) NULL,
  email VARCHAR(255) NULL,
  documento_titolo VARCHAR(200) NOT NULL,
  document_hash VARCHAR(64) NOT NULL,
  provincia CHAR(2) NOT NULL,
  importo_cent INT UNSIGNED NOT NULL,
  stato ENUM('CREATA','IN_ATTESA','PAGATA','SCADUTA','ERRORE') NOT NULL DEFAULT 'CREATA',
  errore VARCHAR(255) NULL,
  ricevuta MEDIUMBLOB NULL,
  ricevuta_tipo VARCHAR(40) NULL,
  pagata_at DATETIME NULL,
  ultimo_controllo_at DATETIME NULL,
  dati_rimossi_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ebollo_token (public_token_hash),
  UNIQUE KEY uq_ebollo_nav (id_dominio, nav),
  KEY idx_ebollo_stato (stato, ultimo_controllo_at),
  KEY idx_ebollo_cf (cf_debitore, created_at),
  KEY idx_ebollo_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lavoro worker `ebollo` (verifica pagamenti, scadenza locale, retention) attivo di default:
-- l'import .autostart e' gia' avvenuto ovunque, senza questa riga partirebbe in pausa.
INSERT IGNORE INTO gil_jobs (name, enabled) VALUES ('ebollo', 1);
