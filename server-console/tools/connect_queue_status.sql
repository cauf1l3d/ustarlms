-- Operator-only aggregate. No new DB permissions for the web console.
\set ON_ERROR_STOP on
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL statement_timeout='3s';
SET LOCAL lock_timeout='500ms';
SET LOCAL search_path=pg_catalog,public;
DO $$
DECLARE
    plan json;
    result json;
    cost numeric;
    query_text text := $query$
    WITH stamp AS (SELECT floor(extract(epoch FROM now()))::bigint AS ts),
    work AS (
        SELECT status, connexpires, ts, timecreated,
               CASE WHEN status IN ('leased','sending') THEN connleaseuntil
                    ELSE nextattempt END AS due_at
        FROM public.mdl_local_ustar_notify_delivery CROSS JOIN stamp
        WHERE channel='telegram' AND connectversion=1
          AND status IN ('pending','retry_wait','leased','sending','uncertain')
    )
    SELECT json_build_object(
        'pending', count(*) FILTER (WHERE status='pending'),
        'retry', count(*) FILTER (WHERE status='retry_wait'),
        'uncertain', count(*) FILTER (WHERE status='uncertain'),
        'expired_waiting', count(*) FILTER (WHERE status IN ('pending','retry_wait') AND connexpires BETWEEN 1 AND ts),
        'expired_leases', count(*) FILTER (WHERE status IN ('leased','sending') AND due_at<=ts),
        'missing_deadline', count(*) FILTER (WHERE status<>'uncertain' AND (coalesce(connexpires,0)<=0 OR due_at IS NULL)),
        'scheduled', count(*) FILTER (WHERE status IN ('pending','retry_wait') AND due_at>ts AND connexpires>ts),
        'due_live', count(*) FILTER (WHERE status IN ('pending','retry_wait') AND due_at<=ts AND connexpires>ts),
        'oldest_due_seconds', max(ts-greatest(due_at,timecreated)) FILTER (
            WHERE status IN ('pending','retry_wait') AND due_at<=ts AND connexpires>ts AND timecreated<=ts)
    ) FROM work
    $query$;
BEGIN
    EXECUTE 'EXPLAIN (FORMAT JSON, ANALYZE FALSE) '||query_text INTO plan;
    cost := (plan->0->'Plan'->>'Total Cost')::numeric;
    IF cost IS NULL OR cost>1000 THEN
        RAISE NOTICE 'SKIP connect_queue cost=%',cost;
        RETURN;
    END IF;
    EXECUTE query_text INTO result;
    RAISE NOTICE 'connect_queue readonly=% cost=% %',current_setting('transaction_read_only'),cost,result;
END $$;
ROLLBACK;
