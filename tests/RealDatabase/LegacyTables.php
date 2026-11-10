<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use PDO;

/** Databases from the older scripts Luster imports from, built as those scripts built them. */
final class LegacyTables
{
    /**
     * The table definitions are Enthusiast 3.1.5's own (install.php and mod_setup.php).
     * Its member tables are named by the owner, so one here has capitals.
     */
    public static function enthusiast(PDO $pdo, string $databaseName, string $memberTable): void
    {
        // These tables are old enough to have been made before strict mode.
        $pdo->exec("SET SESSION sql_mode = ''");

        $pdo->exec(
            "CREATE TABLE `category` (
                `catid` int(5) NOT NULL auto_increment, `catname` varchar(255) NOT NULL default '',
                `parent` int(5) NOT NULL default '0', PRIMARY KEY (`catid`)
            ) ENGINE=MyISAM"
        );
        $pdo->exec(
            "CREATE TABLE `affiliates` (
                `affiliateid` int(5) NOT NULL auto_increment, `url` varchar(254) NOT NULL default '',
                `title` varchar(254) NOT NULL default '', `imagefile` varchar(254) default NULL,
                `email` varchar(254) NOT NULL default '', `added` date default NULL, PRIMARY KEY (`affiliateid`)
            ) ENGINE=MyISAM"
        );
        $pdo->exec(
            "CREATE TABLE `joined` (
                `joinedid` int(10) NOT NULL auto_increment, `catid` varchar(255) NOT NULL default '0',
                `url` varchar(255) NOT NULL default '', `subject` varchar(255) NOT NULL default '',
                `desc` text, `comments` text, `imagefile` varchar(255) default NULL, `added` date default NULL,
                `pending` tinyint(1) NOT NULL default '0', PRIMARY KEY (`joinedid`),
                FULLTEXT KEY `subject` (`subject`,`desc`,`comments`)
            ) ENGINE=MyISAM"
        );
        $pdo->exec(
            "CREATE TABLE `owned` (
                `listingid` int(8) NOT NULL auto_increment, `dbserver` varchar(255) NOT NULL default '',
                `dbuser` varchar(255) NOT NULL default '', `dbpassword` varchar(255) NOT NULL default '',
                `dbdatabase` varchar(255) NOT NULL default '', `dbtable` varchar(255) NOT NULL default '',
                `title` varchar(255) default NULL, `subject` varchar(255) NOT NULL default '',
                `email` varchar(255) NOT NULL default '', `url` varchar(255) default NULL,
                `imagefile` varchar(255) default NULL, `desc` text, `catid` varchar(255) NOT NULL default '0',
                `listingtype` varchar(255) NOT NULL default 'fanlisting', `country` tinyint(1) NOT NULL default '1',
                `affiliates` tinyint(1) NOT NULL default '0', `affiliatesdir` varchar(255) default NULL,
                `dropdown` tinyint(1) NOT NULL default '1', `sort` varchar(255) NOT NULL default 'country',
                `perpage` int(3) NOT NULL default '25', `linktarget` varchar(255) NOT NULL default '_top',
                `additional` text, `joinpage` varchar(255) NOT NULL default 'join.php',
                `listpage` varchar(255) NOT NULL default 'list.php', `updatepage` varchar(255) NOT NULL default 'update.php',
                `lostpasspage` varchar(255) NOT NULL default 'lostpass.php', `emailsignup` text NOT NULL,
                `emailapproved` text NOT NULL, `emailupdate` text NOT NULL, `emaillostpass` text NOT NULL,
                `listtemplate` text NOT NULL, `affiliatestemplate` text, `statstemplate` text,
                `notifynew` tinyint(1) NOT NULL default '1', `holdupdate` tinyint(1) NOT NULL default '0',
                `opened` date default NULL, `status` tinyint(1) NOT NULL default '0',
                PRIMARY KEY (`listingid`), FULLTEXT KEY `title` (`title`,`subject`,`url`,`desc`)
            ) ENGINE=MyISAM"
        );
        $pdo->exec(
            "CREATE TABLE `{$memberTable}` (
                `email` VARCHAR(64) NOT NULL default '', `name` VARCHAR(128) NOT NULL default '',
                `country` VARCHAR(128) NOT NULL default '', `url` VARCHAR(255) default NULL,
                `pending` TINYINT(1) NOT NULL default 0, `password` VARCHAR(255) NOT NULL default '',
                `showemail` TINYINT(1) NOT NULL default 1, `showurl` TINYINT(1) NOT NULL default 1,
                `added` date default NULL, PRIMARY KEY (`email`), FULLTEXT (`email`, `name`, `country`, `url`)
            ) ENGINE=MyISAM"
        );

        $pdo->exec("INSERT INTO `category` (catid, catname, parent) VALUES (1, 'Animals', 0)");
        $stmt = $pdo->prepare(
            "INSERT INTO `owned` (dbserver, dbuser, dbpassword, dbdatabase, dbtable, title, subject, email, url, catid, additional,
                                  emailsignup, emailapproved, emailupdate, emaillostpass, listtemplate, opened, status)
             VALUES ('localhost', 'old', 'old', :database, :tablename, 'Moons', 'Imported Moons', 'owner@example.com', 'https://example.com/moons/', '1', '',
                     '', '', '', '', '', '0000-00-00', 2)"
        );
        $stmt->execute(['database' => $databaseName, 'tablename' => $memberTable]);

        $pdo->exec("INSERT INTO `{$memberTable}` (email, name, country, pending, password, added) VALUES
                    ('moon1@example.com', 'Moon Fan One', 'Canada', 0, '5f4dcc3b5aa765d61d8327deb882cf99', '2009-05-05'),
                    ('moon2@example.com', 'Moon Fan Two', 'Japan', 1, '5f4dcc3b5aa765d61d8327deb882cf99', '0000-00-00')");
        $pdo->exec("INSERT INTO `affiliates` (url, title, email, added) VALUES ('https://example.com/a/', 'A Friend', 'a@example.com', '2011-01-01')");
        $pdo->exec("INSERT INTO `joined` (catid, url, subject, added, pending) VALUES ('1', 'https://example.com/j/', 'Somewhere Joined', '0000-00-00', 0)");

        $pdo->exec('SET SESSION sql_mode = DEFAULT');
    }

    /** Columns taken from the importer's own tests of Listing Admin's tables. */
    public static function listingAdmin(PDO $pdo): void
    {
        $pdo->exec(
            "CREATE TABLE `main` (
                `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY, `title` VARCHAR(255) NOT NULL DEFAULT '',
                `subject` VARCHAR(255) NOT NULL DEFAULT '', `url` VARCHAR(255) NOT NULL DEFAULT '',
                `category` VARCHAR(255) NOT NULL DEFAULT '', `since` DATE NULL, `updated` DATE NULL,
                `fave_fields` TEXT NOT NULL, `trouble` TINYINT NOT NULL DEFAULT 0, `upcoming` TINYINT NOT NULL DEFAULT 0,
                `image` VARCHAR(255) NOT NULL DEFAULT ''
            ) ENGINE=InnoDB"
        );
        $pdo->exec(
            "CREATE TABLE `categories` (`catid` INT NOT NULL AUTO_INCREMENT PRIMARY KEY, `catname` VARCHAR(255) NOT NULL DEFAULT '', `parent` INT NOT NULL DEFAULT 0) ENGINE=InnoDB"
        );
        $pdo->exec(
            "CREATE TABLE `members` (
                `mID` INT NOT NULL AUTO_INCREMENT PRIMARY KEY, `fNiq` INT NOT NULL DEFAULT 0, `mName` VARCHAR(255) NOT NULL DEFAULT '',
                `mEmail` VARCHAR(255) NOT NULL DEFAULT '', `mCountry` VARCHAR(255) NOT NULL DEFAULT '', `mURL` VARCHAR(255) NOT NULL DEFAULT '',
                `mPending` TINYINT NOT NULL DEFAULT 0, `mPassword` VARCHAR(255) NOT NULL DEFAULT '', `mVisible` TINYINT NOT NULL DEFAULT 1,
                `mAdd` DATE NULL, `mExtra` TEXT NOT NULL
            ) ENGINE=InnoDB"
        );
        $pdo->exec(
            "CREATE TABLE `affiliates` (
                `aID` INT NOT NULL AUTO_INCREMENT PRIMARY KEY, `fNiq` VARCHAR(255) NOT NULL DEFAULT '0', `aSubject` VARCHAR(255) NOT NULL DEFAULT '',
                `aURL` VARCHAR(255) NOT NULL DEFAULT '', `aImage` VARCHAR(255) NOT NULL DEFAULT '', `aEmail` VARCHAR(255) NOT NULL DEFAULT ''
            ) ENGINE=InnoDB"
        );
        $pdo->exec(
            "CREATE TABLE `joined` (
                `jID` INT NOT NULL AUTO_INCREMENT PRIMARY KEY, `jSubject` VARCHAR(255) NOT NULL DEFAULT '', `jURL` VARCHAR(255) NOT NULL DEFAULT '',
                `jImage` VARCHAR(255) NOT NULL DEFAULT '', `jCategory` VARCHAR(255) NOT NULL DEFAULT '', `jStatus` TINYINT NOT NULL DEFAULT 0, `jAdd` DATE NULL
            ) ENGINE=InnoDB"
        );

        $pdo->exec("INSERT INTO `categories` (catname, parent) VALUES ('Animals', 0)");
        $pdo->exec("INSERT INTO `main` (id, title, subject, url, category, since, fave_fields) VALUES (1, 'Suns', 'Imported Suns', 'https://example.com/suns/', '1', '2012-02-02', '')");
        $pdo->exec("INSERT INTO `members` (fNiq, mName, mEmail, mCountry, mPassword, mAdd, mExtra) VALUES
                    (1, 'Sun Fan One', 'sun1@example.com', 'Canada', '', '2013-03-03', ''),
                    (1, 'Sun Fan Two', 'sun2@example.com', 'Japan', '', NULL, '')");
        $pdo->exec("INSERT INTO `affiliates` (fNiq, aSubject, aURL, aEmail) VALUES ('1', 'A Friend', 'https://example.com/a/', 'a@example.com')");
        $pdo->exec("INSERT INTO `joined` (jSubject, jURL, jCategory, jStatus, jAdd) VALUES ('Somewhere Joined', 'https://example.com/j/', '1', 0, '2014-04-04')");
    }
}
