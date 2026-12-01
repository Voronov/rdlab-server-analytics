#
# One row per counted request (page view or error page). Kept for "rawRetentionDays", then deleted.
#
CREATE TABLE tx_rdlabserveranalytics_hit (
	uid int(11) unsigned NOT NULL auto_increment,
	crdate int(11) unsigned DEFAULT '0' NOT NULL,
	day int(11) unsigned DEFAULT '0' NOT NULL,
	site varchar(255) DEFAULT '' NOT NULL,
	kind varchar(20) DEFAULT '' NOT NULL,
	page int(11) unsigned DEFAULT '0' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	page_type int(11) unsigned DEFAULT '0' NOT NULL,
	path varchar(1024) DEFAULT '' NOT NULL,
	browser varchar(30) DEFAULT '' NOT NULL,
	os varchar(30) DEFAULT '' NOT NULL,
	device varchar(10) DEFAULT '' NOT NULL,
	country varchar(2) DEFAULT '' NOT NULL,
	region varchar(100) DEFAULT '' NOT NULL,
	visitor varchar(32) DEFAULT '' NOT NULL,

	PRIMARY KEY (uid),
	KEY day_site (day,site)
);
