-- 2.10.5 AK Earn partner connector (core/AkEarn.php): the partner code / visitor id of the person who filled in
-- the public sign-up form, kept until the account is created (approval / OTP can happen later).
ALTER TABLE signups ADD COLUMN ak_ref VARCHAR(20) NULL;
ALTER TABLE signups ADD COLUMN ak_vid CHAR(32) NULL;
