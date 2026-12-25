-- +migrate Up
-- Account deletion (src/Account/UserData.php) runs in one transaction, so every table it changes
-- must be InnoDB: a failure part way then leaves nothing half deleted.
ALTER TABLE `users` ENGINE=InnoDB;
ALTER TABLE `events` ENGINE=InnoDB;
ALTER TABLE `event_reviews` ENGINE=InnoDB;
ALTER TABLE `group_memberships` ENGINE=InnoDB;
ALTER TABLE `logs` ENGINE=InnoDB;
ALTER TABLE `news` ENGINE=InnoDB;
ALTER TABLE `organization_join_requests` ENGINE=InnoDB;
ALTER TABLE `privileges_u` ENGINE=InnoDB;
ALTER TABLE `email_log` ENGINE=InnoDB;

-- Events stay listed when their creator's account is deleted: createdBy becomes NULL.
ALTER TABLE `events` MODIFY `createdBy` int(11) DEFAULT NULL;

-- +migrate Down
ALTER TABLE `events` MODIFY `createdBy` int(11) NOT NULL;
ALTER TABLE `email_log` ENGINE=MyISAM;
ALTER TABLE `privileges_u` ENGINE=MyISAM;
ALTER TABLE `organization_join_requests` ENGINE=MyISAM;
ALTER TABLE `news` ENGINE=MyISAM;
ALTER TABLE `logs` ENGINE=MyISAM;
ALTER TABLE `group_memberships` ENGINE=MyISAM;
ALTER TABLE `event_reviews` ENGINE=MyISAM;
ALTER TABLE `events` ENGINE=MyISAM;
ALTER TABLE `users` ENGINE=MyISAM;
