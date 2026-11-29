-- E-Rechnung BT-10 (Buyer Reference / Käuferreferenz, z. B. Leitweg-ID).
-- Am Kunden gepflegt und beim Erstellen einer Rechnung an der Rechnung
-- gespeichert, damit spätere PDF-Neuerzeugungen den ursprünglichen Wert nutzen.
-- TEXT, weil der Wert bei aktiver Verschlüsselung verschlüsselt abgelegt wird.
ALTER TABLE `tm_customers` ADD COLUMN IF NOT EXISTS `buyer_reference` TEXT DEFAULT NULL AFTER `billing_tax_id`;
ALTER TABLE `tm_invoices`  ADD COLUMN IF NOT EXISTS `buyer_reference` TEXT DEFAULT NULL;
