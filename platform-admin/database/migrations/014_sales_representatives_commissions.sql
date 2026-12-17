-- Run once after migration 013_online_proposal_mpesa_stk.sql.
-- Sales representatives, school-specific contracts and payment-triggered commissions.

ALTER TABLE platform_invoices
 ADD COLUMN is_subscription_payment TINYINT(1) NOT NULL DEFAULT 0 AFTER proposal_id;

CREATE TABLE platform_sales_representatives (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 full_name VARCHAR(160) NOT NULL,
 email VARCHAR(190) NOT NULL,
 phone VARCHAR(60) NOT NULL,
 national_id VARCHAR(40) NULL,
 address VARCHAR(500) NULL,
 status ENUM('active','inactive') NOT NULL DEFAULT 'active',
 notes TEXT NULL,
 created_by BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(id), UNIQUE KEY uq_sales_rep_email(email),
 KEY idx_sales_rep_status(status),
 CONSTRAINT fk_sales_rep_admin FOREIGN KEY(created_by) REFERENCES admin_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE platform_school_referrals (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 representative_id BIGINT UNSIGNED NOT NULL,
 customer_id BIGINT UNSIGNED NOT NULL,
 introduced_on DATE NOT NULL,
 partnership_status ENUM('introduced','partner','ended') NOT NULL DEFAULT 'introduced',
 partner_started_on DATE NULL,
 partner_ended_on DATE NULL,
 notes TEXT NULL,
 created_by BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 UNIQUE KEY uq_school_referral_customer(customer_id),
 KEY idx_school_referral_rep(representative_id,partnership_status),
 CONSTRAINT fk_school_referral_rep FOREIGN KEY(representative_id) REFERENCES platform_sales_representatives(id) ON DELETE RESTRICT,
 CONSTRAINT fk_school_referral_customer FOREIGN KEY(customer_id) REFERENCES platform_customers(id) ON DELETE RESTRICT,
 CONSTRAINT fk_school_referral_admin FOREIGN KEY(created_by) REFERENCES admin_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE platform_sales_contracts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 referral_id BIGINT UNSIGNED NOT NULL,
 contract_number VARCHAR(40) NOT NULL,
 commission_type ENUM('one_time','lifetime_percent','event_percent') NOT NULL,
 commission_amount DECIMAL(14,2) NULL,
 commission_percent DECIMAL(6,3) NULL,
 event_frequency ENUM('one_time','routine') NULL,
 effective_date DATE NOT NULL,
 contract_status ENUM('draft','active','ended') NOT NULL DEFAULT 'draft',
 terms TEXT NULL,
 signed_by_representative TINYINT(1) NOT NULL DEFAULT 0,
 signed_by_company TINYINT(1) NOT NULL DEFAULT 0,
 signed_on DATE NULL,
 created_by BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(id), UNIQUE KEY uq_sales_contract_number(contract_number),
 UNIQUE KEY uq_sales_contract_referral(referral_id),
 KEY idx_sales_contract_status(contract_status),
 CONSTRAINT fk_sales_contract_referral FOREIGN KEY(referral_id) REFERENCES platform_school_referrals(id) ON DELETE RESTRICT,
 CONSTRAINT fk_sales_contract_admin FOREIGN KEY(created_by) REFERENCES admin_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE platform_sales_commissions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 contract_id BIGINT UNSIGNED NOT NULL,
 referral_id BIGINT UNSIGNED NOT NULL,
 invoice_payment_id BIGINT UNSIGNED NOT NULL,
 commission_base DECIMAL(14,2) NOT NULL,
 commission_amount DECIMAL(14,2) NOT NULL,
 status ENUM('accrued','paid','reversed') NOT NULL DEFAULT 'accrued',
 paid_on DATE NULL,
 payout_reference VARCHAR(120) NULL,
 notes VARCHAR(500) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(id),
 UNIQUE KEY uq_sales_commission_payment(invoice_payment_id),
 KEY idx_sales_commission_status(status,created_at),
 KEY idx_sales_commission_contract(contract_id,created_at),
 CONSTRAINT fk_sales_commission_contract FOREIGN KEY(contract_id) REFERENCES platform_sales_contracts(id) ON DELETE RESTRICT,
 CONSTRAINT fk_sales_commission_referral FOREIGN KEY(referral_id) REFERENCES platform_school_referrals(id) ON DELETE RESTRICT,
 CONSTRAINT fk_sales_commission_payment FOREIGN KEY(invoice_payment_id) REFERENCES platform_invoice_payments(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
