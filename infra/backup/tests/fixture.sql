INSERT INTO users (id,name,email,password) VALUES (9100001,'Restore fixture','restore-fixture@example.invalid','not-a-login-secret');
INSERT INTO trading_accounts (id,user_id,name,platform,broker,login) VALUES
 (9100001,9100001,'Fixture master','paper','Fixture','master'),(9100002,9100001,'Fixture follower','paper','Fixture','follower');
INSERT INTO copy_rules (id,user_id,master_account_id,follower_account_id,symbols) VALUES (9100001,9100001,9100001,9100002,JSON_ARRAY('EURUSD'));
INSERT INTO trade_events (id,user_id,master_account_id,event_id,payload_hash,position_ref,kind,symbol,side,volume_micros) VALUES
 (9100001,9100001,9100001,'de93b567-6675-4594-af7f-9bd83aac3511',REPEAT('a',64),'restored-open','open','EURUSD','buy',100000),
 (9100002,9100001,9100001,'de93b567-6675-4594-af7f-9bd83aac3512',REPEAT('b',64),'restored-pending','open','EURUSD','sell',200000);
INSERT INTO copy_executions (id,user_id,trade_event_id,copy_rule_id,status,volume_micros) VALUES
 (9100001,9100001,9100001,9100001,'simulated',100000),(9100002,9100001,9100002,9100001,'pending',NULL);
INSERT INTO paper_positions (user_id,copy_rule_id,follower_account_id,position_ref,symbol,side,volume_micros) VALUES
 (9100001,9100001,9100002,'restored-open','EURUSD','buy',100000);
INSERT INTO billing_usage_periods (user_id,period_start,reserved_count,consumed_count) VALUES (9100001,'2026-12-01',1,1);
INSERT INTO billing_usages (user_id,reference,period_start,status) VALUES
 (9100001,'fixture:confirmed','2026-12-01','consumed'),(9100001,'fixture:uncertain','2026-12-01','reserved'),(9100001,'fixture:refused','2026-12-01','released');
CREATE TABLE backup_probe (id BIGINT PRIMARY KEY,label VARCHAR(100),payload LONGBLOB,note TEXT NULL) ENGINE=InnoDB;
CREATE TABLE backup_probe_audit (id BIGINT PRIMARY KEY AUTO_INCREMENT,probe_id BIGINT NOT NULL) ENGINE=InnoDB;
INSERT INTO backup_probe VALUES (1,'quotes '' and euro €',0x0001020A0DFF,NULL);
CREATE TRIGGER backup_probe_insert AFTER INSERT ON backup_probe FOR EACH ROW INSERT INTO backup_probe_audit(probe_id) VALUES (NEW.id);
INSERT INTO backup_probe VALUES (2,'second',0xFFFEFD,'line\nwith newline');
CREATE VIEW backup_probe_view AS SELECT id,label,OCTET_LENGTH(payload) AS bytes FROM backup_probe;
DELIMITER ;;
CREATE PROCEDURE backup_probe_count(OUT n BIGINT) READS SQL DATA
BEGIN
 SELECT COUNT(*) INTO n FROM backup_probe;
END;;
CREATE EVENT backup_probe_disabled ON SCHEDULE EVERY 1 DAY STARTS '2030-01-01 00:00:00' DISABLE DO
 INSERT INTO backup_probe_audit(probe_id) VALUES (999);;
DELIMITER ;
