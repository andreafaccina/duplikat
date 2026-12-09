SELECT 'account_owner', COUNT(*) FROM trading_accounts a LEFT JOIN users u ON u.id=a.user_id WHERE u.id IS NULL;
SELECT 'rule_owner', COUNT(*) FROM copy_rules r LEFT JOIN trading_accounts m ON m.id=r.master_account_id LEFT JOIN trading_accounts f ON f.id=r.follower_account_id
WHERE m.id IS NULL OR f.id IS NULL OR m.user_id<>r.user_id OR f.user_id<>r.user_id;
SELECT 'execution_owner', COUNT(*) FROM copy_executions e LEFT JOIN copy_rules r ON r.id=e.copy_rule_id LEFT JOIN trade_events t ON t.id=e.trade_event_id
WHERE r.id IS NULL OR t.id IS NULL OR e.user_id<>r.user_id OR e.user_id<>t.user_id OR t.master_account_id<>r.master_account_id;
SELECT 'terminal_owner', COUNT(*) FROM terminal_copies c LEFT JOIN copy_rules r ON r.id=c.copy_rule_id WHERE r.id IS NULL OR c.user_id<>r.user_id;
SELECT 'ctrader_owner', COUNT(*) FROM ctrader_copies c LEFT JOIN copy_rules r ON r.id=c.copy_rule_id WHERE r.id IS NULL OR c.user_id<>r.user_id;
SELECT 'quota_counters', COUNT(*) FROM billing_usage_periods p LEFT JOIN (
 SELECT user_id,period_start,SUM(status='reserved') AS reserved_total,SUM(status='consumed') AS consumed_total FROM billing_usages GROUP BY user_id,period_start
) u ON u.user_id=p.user_id AND u.period_start=p.period_start
WHERE p.reserved_count<>COALESCE(u.reserved_total,0) OR p.consumed_count<>COALESCE(u.consumed_total,0);
SELECT 'quota_period_missing', COUNT(*) FROM billing_usages u LEFT JOIN billing_usage_periods p ON p.user_id=u.user_id AND p.period_start=u.period_start
WHERE u.status IN ('reserved','consumed') AND p.id IS NULL;
