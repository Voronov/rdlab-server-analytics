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

#
# Daily totals per site and dimension ("site", "page", "device", "browser", "os", "country", "region", "notfound", "forbidden").
#
CREATE TABLE tx_rdlabserveranalytics_daily (
	uid int(11) unsigned NOT NULL auto_increment,
	day int(11) unsigned DEFAULT '0' NOT NULL,
	site varchar(255) DEFAULT '' NOT NULL,
	dimension varchar(20) DEFAULT '' NOT NULL,
	item varchar(1024) DEFAULT '' NOT NULL,
	page int(11) unsigned DEFAULT '0' NOT NULL,
	language int(11) DEFAULT '0' NOT NULL,
	views int(11) unsigned DEFAULT '0' NOT NULL,
	visitors int(11) unsigned DEFAULT '0' NOT NULL,

	PRIMARY KEY (uid),
	KEY site_dimension_day (site,dimension,day),
	KEY dimension_page_day (dimension,page,day)
);
