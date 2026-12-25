-- +migrate Up
-- Room for password_hash() output (bcrypt is 60 characters, argon2id about 100); sha1 hashes were
-- 40. Old hashes stay as they are and are replaced at each user's next login.
ALTER TABLE `users` MODIFY `password` varchar(255) DEFAULT NULL;

-- +migrate Down
-- Only safe while every hash is still 40 characters.
ALTER TABLE `users` MODIFY `password` varchar(50) DEFAULT NULL;
