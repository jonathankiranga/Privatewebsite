-- Store one company-wide PNG signature for all printed sales representative contracts.
CREATE TABLE platform_company_settings (
 id TINYINT UNSIGNED NOT NULL,
 signature_filename VARCHAR(80) NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO platform_company_settings(id,signature_filename) VALUES(1,NULL);
