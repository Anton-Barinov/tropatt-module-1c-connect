-- Operational cursor is harmless after uninstall; a reinstall starts its
-- round-robin sweep from the first organization again.
DELETE FROM `mod_crm_one_c_connect_runtime_state` WHERE `state_key` LIKE 'cron.%';
