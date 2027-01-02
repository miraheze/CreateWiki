CREATE TABLE /*_*/cw_redirects (
  cr_source VARCHAR(255) NOT NULL PRIMARY KEY,
  cr_domain VARCHAR(255) NOT NULL,
  cr_target VARCHAR(64) NOT NULL,
  cr_type VARCHAR(16) NOT NULL,
  cr_expiry BINARY(14) NULL,
  cr_timestamp BINARY(14) NOT NULL,
  cr_performer VARCHAR(255) NOT NULL DEFAULT '',
  cr_reason TEXT NULL
) /*$wgDBTableOptions*/;

CREATE INDEX /*i*/cr_target ON /*_*/cw_redirects (cr_target);
CREATE INDEX /*i*/cr_expiry ON /*_*/cw_redirects (cr_expiry);
