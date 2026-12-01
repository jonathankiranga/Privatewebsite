-- Run once after migrations 009, 010 and 012.
-- Connects accepted proposals to their invoice and records Daraja STK attempts/callbacks.
ALTER TABLE platform_invoices
  ADD COLUMN discount_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER subtotal,
  ADD COLUMN proposal_id BIGINT UNSIGNED NULL AFTER customer_id,
  ADD UNIQUE KEY uq_platform_invoice_proposal (proposal_id),
  ADD CONSTRAINT fk_platform_invoice_proposal
    FOREIGN KEY (proposal_id) REFERENCES platform_proposals(id) ON DELETE RESTRICT;

CREATE TABLE platform_mpesa_stk_requests (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  proposal_id BIGINT UNSIGNED NOT NULL,
  invoice_id BIGINT UNSIGNED NOT NULL,
  phone_number VARCHAR(16) NOT NULL,
  amount DECIMAL(14,2) NOT NULL,
  account_reference VARCHAR(40) NOT NULL,
  status ENUM('pending','success','failed','review') NOT NULL DEFAULT 'pending',
  merchant_request_id VARCHAR(100) NULL,
  checkout_request_id VARCHAR(100) NULL,
  response_code VARCHAR(20) NULL,
  response_description VARCHAR(500) NULL,
  result_code VARCHAR(20) NULL,
  result_description VARCHAR(500) NULL,
  mpesa_receipt_number VARCHAR(40) NULL,
  transaction_date DATETIME NULL,
  callback_payload JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_mpesa_checkout_request (checkout_request_id),
  UNIQUE KEY uq_mpesa_receipt_number (mpesa_receipt_number),
  KEY idx_mpesa_proposal_status (proposal_id,status,created_at),
  KEY idx_mpesa_invoice (invoice_id,created_at),
  CONSTRAINT fk_mpesa_proposal FOREIGN KEY (proposal_id) REFERENCES platform_proposals(id) ON DELETE RESTRICT,
  CONSTRAINT fk_mpesa_invoice FOREIGN KEY (invoice_id) REFERENCES platform_invoices(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
