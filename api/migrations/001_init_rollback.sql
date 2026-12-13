-- Uninstall revokes the stored module secrets (API password, callback token
-- digests are cleared above, per-workspace crypto keys) and preserves all
-- business tables. The rows are recreated on demand by a later install.
DELETE FROM `connector_credentials` WHERE `module_name` = 'crm.one-c-connect';
