-- Convert school-specific sales contracts into one ongoing agreement per representative.
-- Apply after migration 014_sales_representatives_commissions.sql.

ALTER TABLE platform_sales_contracts
 ADD COLUMN representative_id BIGINT UNSIGNED NULL AFTER id;

UPDATE platform_sales_contracts sc
 INNER JOIN platform_school_referrals r ON r.id=sc.referral_id
 SET sc.representative_id=r.representative_id;

ALTER TABLE platform_sales_contracts
 MODIFY representative_id BIGINT UNSIGNED NOT NULL,
 MODIFY referral_id BIGINT UNSIGNED NULL,
 DROP INDEX uq_sales_contract_referral,
 ADD UNIQUE KEY uq_sales_contract_representative(representative_id),
 ADD KEY idx_sales_contract_referral(referral_id),
 ADD CONSTRAINT fk_sales_contract_representative
   FOREIGN KEY(representative_id) REFERENCES platform_sales_representatives(id) ON DELETE RESTRICT;
