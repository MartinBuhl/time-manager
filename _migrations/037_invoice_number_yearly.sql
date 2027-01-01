-- Rechnungsnummer jedes Jahr neu beginnen (1 = ja). Die erste Rechnung eines
-- Jahres erhält dann invoice_number_start.
INSERT IGNORE INTO `tm_configuration`
    (`configuration_key`, `configuration_value`, `configuration_group_id`, `sort_order`) VALUES
('invoice_number_yearly', '0', 2, 55);
