-- +migrate Up
-- Venue street addresses, in parts (schema.org PostalAddress); all optional, as many countries
-- have no postcodes. The country is venues.country.
ALTER TABLE `venues`
    ADD COLUMN `streetAddress` varchar(255) DEFAULT NULL,
    ADD COLUMN `locality` varchar(100) DEFAULT NULL,
    ADD COLUMN `region` varchar(100) DEFAULT NULL,
    ADD COLUMN `postalCode` varchar(20) DEFAULT NULL;

-- +migrate Down
ALTER TABLE `venues` DROP COLUMN `postalCode`, DROP COLUMN `region`, DROP COLUMN `locality`, DROP COLUMN `streetAddress`;
