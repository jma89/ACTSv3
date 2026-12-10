-- =====================================================================
-- ACTS v3 - reference schema (MariaDB 10.6+)
-- Single organization per database instance.
-- Conventions: InnoDB, utf8mb4, DECIMAL(10,2) money, DATETIME stamps.
-- Tables are ordered so all FKs resolve at CREATE time.
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- Identity
-- ---------------------------------------------------------------------

CREATE TABLE profiles (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  first_name    VARCHAR(100) NOT NULL,
  last_name     VARCHAR(100) NOT NULL,
  email         VARCHAR(255) NULL,
  phone         VARCHAR(50)  NULL,
  address_line1 VARCHAR(255) NULL,
  address_line2 VARCHAR(255) NULL,
  city          VARCHAR(100) NULL,
  state_prov    VARCHAR(100) NULL,
  postal_code   VARCHAR(20)  NULL,
  birth_date    DATE NULL,
  notes         TEXT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE involvements (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL,   -- leader, counselor, parent/guardian...
  description VARCHAR(255) NULL,
  UNIQUE KEY uq_involvements_name (name)
) ENGINE=InnoDB;

CREATE TABLE profile_involvements (
  profile_id     INT UNSIGNED NOT NULL,
  involvement_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (profile_id, involvement_id),
  CONSTRAINT fk_pi_profile FOREIGN KEY (profile_id) REFERENCES profiles(id) ON DELETE CASCADE,
  CONSTRAINT fk_pi_involve FOREIGN KEY (involvement_id) REFERENCES involvements(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- master/slave links (parent/child). Two-way capable: either profile may be
-- master in a separate row. promote.php sets broken_at when the link is
-- severed at spin-out; otherwise parent control survives promotion.
CREATE TABLE profile_links (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  master_profile_id INT UNSIGNED NOT NULL,
  slave_profile_id  INT UNSIGNED NOT NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  broken_at         DATETIME NULL,
  CONSTRAINT fk_pl_master FOREIGN KEY (master_profile_id) REFERENCES profiles(id),
  CONSTRAINT fk_pl_slave  FOREIGN KEY (slave_profile_id)  REFERENCES profiles(id)
) ENGINE=InnoDB;
-- App invariant: at most one unbroken link per ordered (master, slave) pair.

CREATE TABLE permissions (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL,
  description VARCHAR(255) NULL,
  UNIQUE KEY uq_permissions_name (name)
) ENGINE=InnoDB;

CREATE TABLE permission_templates (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(100) NOT NULL,
  description VARCHAR(255) NULL,
  UNIQUE KEY uq_ptemplates_name (name)
) ENGINE=InnoDB;

CREATE TABLE template_permission_rules (
  template_id   INT UNSIGNED NOT NULL,
  permission_id INT UNSIGNED NOT NULL,
  effect ENUM('granted','denied') NOT NULL,
  PRIMARY KEY (template_id, permission_id),
  CONSTRAINT fk_tpr_template   FOREIGN KEY (template_id)   REFERENCES permission_templates(id) ON DELETE CASCADE,
  CONSTRAINT fk_tpr_permission FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE accounts (
  id                     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  profile_id             INT UNSIGNED NOT NULL,
  username               VARCHAR(150) NOT NULL,
  password_hash          VARCHAR(255) NOT NULL,
  permission_template_id INT UNSIGNED NULL,
  must_change_password   TINYINT(1) NOT NULL DEFAULT 0,  -- account_security.php flow
  is_active              TINYINT(1) NOT NULL DEFAULT 1,
  last_login_at          DATETIME NULL,
  created_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_accounts_username (username),
  UNIQUE KEY uq_accounts_profile (profile_id),           -- 1 account : 1 profile
  CONSTRAINT fk_accounts_profile  FOREIGN KEY (profile_id)             REFERENCES profiles(id),
  CONSTRAINT fk_accounts_template FOREIGN KEY (permission_template_id) REFERENCES permission_templates(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Catalog: events, occurrences, options
-- ---------------------------------------------------------------------

CREATE TABLE events (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(200) NOT NULL,
  description     TEXT NULL,
  counselor_start DATE NULL,
  counselor_end   DATE NULL,
  reg_open_at     DATETIME NULL,      -- event-level registration window
  reg_close_at    DATETIME NULL,
  deposit_default DECIMAL(10,2) NOT NULL DEFAULT 0,  -- occurrences may override
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE occurrences (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id         INT UNSIGNED NOT NULL,
  name             VARCHAR(200) NOT NULL,
  start_date       DATE NOT NULL,
  end_date         DATE NOT NULL,
  price            DECIMAL(10,2) NOT NULL DEFAULT 0,
  options_json     JSON NULL,        -- packed option config; materialized into option_varieties
  capacity         INT UNSIGNED NOT NULL DEFAULT 0,  -- slot count; 0 = unlimited
  deposit_override DECIMAL(10,2) NULL,  -- effective deposit = COALESCE(this, event.deposit_default)
  open_at          DATETIME NULL,    -- occurrence-level registration window
  close_at         DATETIME NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_occ_event FOREIGN KEY (event_id) REFERENCES events(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Registrations
-- ---------------------------------------------------------------------

CREATE TABLE registrations (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  profile_id      INT UNSIGNED NOT NULL,
  occurrence_id   INT UNSIGNED NOT NULL,   -- exactly one occurrence per registration
  status ENUM('unpaid','partial','deposit_paid','fully_paid') NOT NULL DEFAULT 'unpaid',
  amount_owed     DECIMAL(10,2) NOT NULL DEFAULT 0,  -- price + selections - discounts (recomputed on change)
  amount_paid     DECIMAL(10,2) NOT NULL DEFAULT 0,
  deposit_paid_at DATETIME NULL,          -- FIFO key for slot assignment
  slot_number     INT UNSIGNED NULL,      -- non-NULL only while holding a slot
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_reg_profile_occ (profile_id, occurrence_id),
  KEY idx_reg_occ_qual (occurrence_id, status, deposit_paid_at, id),
  CONSTRAINT fk_reg_profile    FOREIGN KEY (profile_id)    REFERENCES profiles(id),
  CONSTRAINT fk_reg_occurrence FOREIGN KEY (occurrence_id) REFERENCES occurrences(id)
) ENGINE=InnoDB;

CREATE TABLE registration_status_history (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  registration_id     INT UNSIGNED NOT NULL,
  from_status         VARCHAR(20) NULL,
  to_status           VARCHAR(20) NOT NULL,
  reason              VARCHAR(255) NULL,   -- 'payment','refund','discount_applied',...
  changed_by_account_id INT UNSIGNED NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_rsh_registration (registration_id),
  CONSTRAINT fk_rsh_registration FOREIGN KEY (registration_id)     REFERENCES registrations(id) ON DELETE CASCADE,
  CONSTRAINT fk_rsh_account      FOREIGN KEY (changed_by_account_id) REFERENCES accounts(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Options (normalized view of occurrences.options_json)
-- ---------------------------------------------------------------------

CREATE TABLE options (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(200) NOT NULL,   -- t-shirt, meals...
  kind        VARCHAR(100) NULL,       -- general type bucket
  description TEXT NULL
) ENGINE=InnoDB;

CREATE TABLE option_attributes (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  option_id  INT UNSIGNED NOT NULL,
  name       VARCHAR(100) NOT NULL,    -- size, color...
  value      VARCHAR(255) NULL,        -- 'M', 'red' (NULL = free choice)
  sort_order INT NOT NULL DEFAULT 0,
  CONSTRAINT fk_oa_option FOREIGN KEY (option_id) REFERENCES options(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Per-occurrence materialization of the option config: an option as offered
-- in one specific occurrence, with that occurrence's overrides.
CREATE TABLE option_varieties (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  occurrence_id  INT UNSIGNED NOT NULL,
  option_id      INT UNSIGNED NOT NULL,
  required       TINYINT(1) NOT NULL DEFAULT 0,
  price_override DECIMAL(10,2) NULL,
  available      TINYINT(1) NOT NULL DEFAULT 1,
  sort_order     INT NOT NULL DEFAULT 0,
  UNIQUE KEY uq_variety_occ_option (occurrence_id, option_id),
  CONSTRAINT fk_ov_occurrence FOREIGN KEY (occurrence_id) REFERENCES occurrences(id) ON DELETE CASCADE,
  CONSTRAINT fk_ov_option     FOREIGN KEY (option_id)     REFERENCES options(id)     ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE option_selections (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  registration_id  INT UNSIGNED NOT NULL,
  variety_id       INT UNSIGNED NOT NULL,
  quantity         SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  attribute_values JSON NULL,          -- {"size":"M","color":"red"}
  unit_price       DECIMAL(10,2) NOT NULL DEFAULT 0,  -- snapshot at selection time
  CONSTRAINT fk_os_registration FOREIGN KEY (registration_id) REFERENCES registrations(id) ON DELETE CASCADE,
  CONSTRAINT fk_os_variety      FOREIGN KEY (variety_id)      REFERENCES option_varieties(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Money: invoices, payments, donations, vouchers, discounts, ledger
-- ---------------------------------------------------------------------

CREATE TABLE invoices (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  registration_id INT UNSIGNED NOT NULL,
  amount_due      DECIMAL(10,2) NOT NULL,
  amount_paid     DECIMAL(10,2) NOT NULL DEFAULT 0,
  status ENUM('open','paid','void') NOT NULL DEFAULT 'open',
  issued_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  due_at          DATETIME NULL,
  CONSTRAINT fk_inv_registration FOREIGN KEY (registration_id) REFERENCES registrations(id) ON DELETE CASCADE
) ENGINE=InnoDB;
-- App invariant: one non-void invoice per registration.

CREATE TABLE donations (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  profile_id INT UNSIGNED NOT NULL,
  amount     DECIMAL(10,2) NOT NULL,
  note       VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_don_profile FOREIGN KEY (profile_id) REFERENCES profiles(id)
) ENGINE=InnoDB;

-- Payments are METADATA ONLY. Never store PAN/CVV/track data - not in this
-- table, not in sessions, not in logs. last4 only as returned by gateway.
-- Amounts are SIGNED: payments positive, refunds negative (same table).
CREATE TABLE payments (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  profile_id    INT UNSIGNED NOT NULL,
  invoice_id    INT UNSIGNED NULL,     -- NULL for donations / direct credits
  donation_id   INT UNSIGNED NULL,
  amount        DECIMAL(10,2) NOT NULL,
  method ENUM('cc','voucher','cash','other') NOT NULL,
  gateway_name  VARCHAR(50) NULL,      -- e.g. 'authorize_net'
  gateway_tx_id VARCHAR(100) NULL,     -- processor transaction id (idempotency key)
  card_last4    VARCHAR(4) NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_pay_invoice (invoice_id),
  UNIQUE KEY uq_pay_gateway_tx (gateway_name, gateway_tx_id),
  CONSTRAINT fk_pay_profile  FOREIGN KEY (profile_id)  REFERENCES profiles(id),
  CONSTRAINT fk_pay_invoice  FOREIGN KEY (invoice_id)  REFERENCES invoices(id),
  CONSTRAINT fk_pay_donation FOREIGN KEY (donation_id) REFERENCES donations(id)
) ENGINE=InnoDB;

-- Vouchers: liability until redemption or expiration, then revenue.
CREATE TABLE vouchers (
  id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code                 VARCHAR(40) NOT NULL,
  face_value           DECIMAL(10,2) NOT NULL,   -- amount loaded onto the voucher
  balance              DECIMAL(10,2) NOT NULL,   -- remaining; decreases on redemption
  max_per_registration DECIMAL(10,2) NULL,       -- optional cap per registration; NULL = no cap
  event_id             INT UNSIGNED NULL,        -- NULL = good for any event
  all_occurrences      TINYINT(1) NOT NULL DEFAULT 1,  -- 1 = every occurrence of the event (incl. later-added); 0 = only listed
  status ENUM('active','redeemed','expired') NOT NULL DEFAULT 'active',
  expires_at           DATETIME NULL,
  redeemed_at          DATETIME NULL,
  created_by_profile_id INT UNSIGNED NULL,
  notes                VARCHAR(255) NULL,
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_vouchers_code (code),
  CONSTRAINT fk_v_event   FOREIGN KEY (event_id)            REFERENCES events(id),
  CONSTRAINT fk_v_creator FOREIGN KEY (created_by_profile_id) REFERENCES profiles(id)
) ENGINE=InnoDB;

CREATE TABLE voucher_occurrences (
  voucher_id    INT UNSIGNED NOT NULL,
  occurrence_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (voucher_id, occurrence_id),
  CONSTRAINT fk_vo_voucher   FOREIGN KEY (voucher_id)    REFERENCES vouchers(id)    ON DELETE CASCADE,
  CONSTRAINT fk_vo_occurrence FOREIGN KEY (occurrence_id) REFERENCES occurrences(id) ON DELETE CASCADE
) ENGINE=InnoDB;
-- Scope semantics: event_id NULL -> any event. Otherwise all_occurrences=1 ->
-- every occurrence of that event (including ones added later); =0 -> only the
-- rows listed in voucher_occurrences.

CREATE TABLE voucher_invoices (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  voucher_id     INT UNSIGNED NOT NULL,
  invoice_id     INT UNSIGNED NOT NULL,
  amount_applied DECIMAL(10,2) NOT NULL,
  applied_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_vinv_invoice (invoice_id),
  CONSTRAINT fk_vinv_voucher FOREIGN KEY (voucher_id) REFERENCES vouchers(id),
  CONSTRAINT fk_vinv_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id)
) ENGINE=InnoDB;

-- Discount codes: scoped like vouchers; percent or dollar; optional
-- qualification conditions (see discount_conditions, all AND-ed).
CREATE TABLE discounts (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code            VARCHAR(40) NOT NULL,
  name            VARCHAR(200) NULL,
  discount_type ENUM('percent','amount') NOT NULL,
  discount_value  DECIMAL(10,2) NOT NULL,   -- percent (1-100) or dollars
  event_id        INT UNSIGNED NULL,        -- NULL = any event
  all_occurrences TINYINT(1) NOT NULL DEFAULT 1,  -- same semantics as vouchers
  max_uses        INT UNSIGNED NULL,        -- NULL = unlimited
  uses            INT UNSIGNED NOT NULL DEFAULT 0,
  start_date      DATE NULL,
  end_date        DATE NULL,
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_discounts_code (code),
  CONSTRAINT fk_d_event FOREIGN KEY (event_id) REFERENCES events(id)
) ENGINE=InnoDB;

CREATE TABLE discount_occurrences (
  discount_id   INT UNSIGNED NOT NULL,
  occurrence_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (discount_id, occurrence_id),
  CONSTRAINT fk_do_discount   FOREIGN KEY (discount_id)   REFERENCES discounts(id)   ON DELETE CASCADE,
  CONSTRAINT fk_do_occurrence FOREIGN KEY (occurrence_id) REFERENCES occurrences(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Qualification conditions for a discount. ALL listed conditions must be met.
CREATE TABLE discount_conditions (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  discount_id    INT UNSIGNED NOT NULL,
  condition_type ENUM('sibling_registration','other_occurrence_registration','manual_approval') NOT NULL,
  params JSON NULL,   -- e.g. {"scope":"event"} relaxes sibling check to whole event
  UNIQUE KEY uq_dc_discount_type (discount_id, condition_type),
  CONSTRAINT fk_dc_discount FOREIGN KEY (discount_id) REFERENCES discounts(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- A discount applied (or pending approval) against a registration.
CREATE TABLE registration_discounts (
  id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  registration_id      INT UNSIGNED NOT NULL,
  discount_id          INT UNSIGNED NOT NULL,
  status ENUM('pending_approval','applied','rejected') NOT NULL DEFAULT 'applied',
  approved_by_account_id INT UNSIGNED NULL,
  approved_at          DATETIME NULL,
  applied_amount       DECIMAL(10,2) NOT NULL DEFAULT 0,  -- snapshot at (re)computation
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_rd_registration (registration_id),
  CONSTRAINT fk_rd_registration FOREIGN KEY (registration_id)      REFERENCES registrations(id) ON DELETE CASCADE,
  CONSTRAINT fk_rd_discount     FOREIGN KEY (discount_id)          REFERENCES discounts(id),
  CONSTRAINT fk_rd_approver     FOREIGN KEY (approved_by_account_id) REFERENCES accounts(id)
) ENGINE=InnoDB;

-- Ledger: every financial event posts offsetting debit/credit entries so
-- SUM(amount) = 0 always holds (testable invariant). Sign convention:
-- positive = debit, negative = credit. See docs for the event table.
CREATE TABLE ledger_entries (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  -- No 'refund' type: a refund posts the exact reversal of its payment
  -- (receivable +X, cash -X); context lives in memo.
  entry_type ENUM('cash','receivable','voucher_liability','revenue','discount') NOT NULL,
  registration_id INT UNSIGNED NULL,
  invoice_id      INT UNSIGNED NULL,
  voucher_id      INT UNSIGNED NULL,
  amount          DECIMAL(12,2) NOT NULL,   -- signed (debit + / credit -)
  memo            VARCHAR(255) NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ledger_type (entry_type, created_at),
  CONSTRAINT fk_le_registration FOREIGN KEY (registration_id) REFERENCES registrations(id) ON DELETE SET NULL,
  CONSTRAINT fk_le_invoice      FOREIGN KEY (invoice_id)      REFERENCES invoices(id)      ON DELETE SET NULL,
  CONSTRAINT fk_le_voucher      FOREIGN KEY (voucher_id)      REFERENCES vouchers(id)      ON DELETE SET NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Communication & configuration
-- ---------------------------------------------------------------------

CREATE TABLE messages (
  id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  from_account_id    INT UNSIGNED NULL,
  to_registration_id INT UNSIGNED NOT NULL,
  subject            VARCHAR(255) NOT NULL,
  body               TEXT NOT NULL,
  delivered_at       DATETIME NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_msg_from        FOREIGN KEY (from_account_id)    REFERENCES accounts(id),
  CONSTRAINT fk_msg_registration FOREIGN KEY (to_registration_id) REFERENCES registrations(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE emails (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sent_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  action     VARCHAR(100) NOT NULL,   -- 'slot_acquired','waitlisted','invoice_issued',...
  subject    VARCHAR(255) NOT NULL,
  to_email   VARCHAR(255) NOT NULL,
  cc_emails  TEXT NULL,
  bcc_emails TEXT NULL,
  body       TEXT NULL,
  error      VARCHAR(255) NULL,       -- NULL = sent OK
  KEY idx_emails_action (action, sent_at)
) ENGINE=InnoDB;

CREATE TABLE system_properties (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  prop_key   VARCHAR(100) NOT NULL,
  prop_value TEXT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_sysprop_key (prop_key)
) ENGINE=InnoDB;
-- Expected keys: org_name, contact_email, contact_phone, org_address,
-- mail_host, mail_port, mail_username, mail_password,
-- payment_gateway ('authorize_net'), gateway credentials (stored encrypted),
-- payment_flow (optional preference: 'redirect' | 'server_post'; absent =
-- the gateway's primary flow - see Acts\Payment\FlowNegotiator),
-- season_close_date.
