-- Workspace-owned custom server profile. The built-in cloud presets stay fixed;
-- the module stores the administrator's own HTTPS endpoint, transport,
-- capabilities and quota as a normalized JSON profile next to the connection.
ALTER TABLE `mod_crm_one_c_connect_configs`
  ADD COLUMN `custom_profile` MEDIUMTEXT NULL AFTER `credential_ref`;

ALTER TABLE `mod_crm_one_c_connect_config_drafts`
  ADD COLUMN `custom_profile` MEDIUMTEXT NULL AFTER `credential_ref`;
