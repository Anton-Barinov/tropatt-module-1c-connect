-- Uninstall stops the inbound channel and cancels pending deliveries while
-- keeping the tables and workspace bindings for recovery or reinstall.
UPDATE `mod_crm_one_c_connect_configs`
  SET `active` = 0, `verified_at` = NULL, `enabled_since` = NULL,
      `routing_epoch` = `routing_epoch` + 1, `updated_at` = UTC_TIMESTAMP()
  WHERE `profile_id` <> 'reservation';

UPDATE `mod_crm_one_c_connect_menu_configs`
  SET `subscription_state` = 'disabled', `current_digest` = NULL,
      `previous_digest` = NULL, `rotate_until` = NULL,
      `verification_binding_id` = NULL, `verification_deadline` = NULL,
      `test_replied_at` = NULL, `updated_at` = UTC_TIMESTAMP();

UPDATE `mod_crm_one_c_connect_outbox`
  SET `state` = 'suppressed', `reason` = 'module_uninstalled', `updated_at` = UTC_TIMESTAMP()
  WHERE `state` IN ('pending', 'retry_wait', 'claimed');

UPDATE `mod_crm_one_c_connect_imports`
  SET `state` = 'cancelled', `reason` = 'module_uninstalled', `updated_at` = UTC_TIMESTAMP()
  WHERE `state` IN ('reserved', 'pending', 'retry_wait', 'claimed');

UPDATE `mod_crm_one_c_connect_inbox`
  SET `state` = 'expired', `updated_at` = UTC_TIMESTAMP()
  WHERE `state` IN ('received', 'processing');
