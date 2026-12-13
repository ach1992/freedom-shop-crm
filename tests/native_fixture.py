"""Fixture-only adaptation to the exact installed Native DDL.

Older, still-qualifiable source trees require some insert fields retired by
v0.17.0. Supply them only when present in the disposable schema; current
Native runtime and CRM queries never depend on them.
"""
from contextlib import contextmanager


def optional_insert_fields(sql, table, **expressions):
    # Names/SQL expressions are static synthetic fixture inputs, never API
    # parameters. SHOW COLUMNS is executed on the owned test database.
    available = {line.split("\t", 1)[0]
                 for line in sql(f"SHOW COLUMNS FROM {table}").splitlines()}
    selected = [(name, expression) for name, expression in expressions.items()
                if name in available]
    return ("".join("," + name for name, _ in selected),
            "".join("," + expression for _, expression in selected))

def retained_attempt(sql, pay_id, provider, stage, now, *, provider_status=None, pinned=False):
    """One synthetic retained Native attempt; no real payment or provider call."""
    pc,pv=optional_insert_fields(sql,"payment_attempts",order_hash=f"(SELECT hash_id FROM pays WHERE id={pay_id})")
    status="NULL" if provider_status is None else "'"+provider_status+"'"
    pin="REPEAT('a',64)" if pinned else "NULL"
    deadline=now-60 if pinned else "NULL"
    sql(f"INSERT INTO payment_attempts(pay_row_id,provider,quote_amount,quote_currency,stage,provider_status,created_at,invoice_expires_at,wallet_invoice_sha256{pc}) "
        f"VALUES({pay_id},'{provider}',100,'IRT','{stage}',{status},FROM_UNIXTIME({now-86400}),{deadline},{pin}{pv})")
    return int(sql(f"SELECT id FROM payment_attempts WHERE pay_row_id={pay_id}"))


def retained_settled_attempt(sql, pay_id, operation_id, now, funding):
    """Fixture projection of Native paid/done and the original credit link.

    The operation and its own service debit are independent retained facts.
    These fixtures exercise observation, not receipt proof verification.
    """
    aid=retained_attempt(sql,pay_id,"bank_transfer","done",now,pinned=True)
    sql(f"""INSERT INTO wallet_entries(source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at)
        SELECT 'payment_credit',CAST(p.id AS CHAR),0,u.id,p.user_id,p.price,1000,1000+p.price,9001,NOW(6)
        FROM pays p JOIN users u ON u.userid=p.user_id WHERE p.id={pay_id}""")
    credit=int(sql(f"SELECT id FROM wallet_entries WHERE source_kind='payment_credit' AND source_ref='{pay_id}' AND leg=0"))
    sql(f"UPDATE payment_attempts SET service_operation_id={operation_id},wallet_credit_entry_id={credit},"
        f"wallet_credit_basis='manual',wallet_funding_result='{funding}' WHERE id={aid}; "
        f"UPDATE pays SET state='paid',draft_expires_at={now+86400} WHERE id={pay_id}")
    return aid,credit


@contextmanager
def temporary_paid_checkout(sql, uid, request_at, now, *, stage="cancelled"):
    """Temporary retained fixture on an already registered synthetic owner."""
    assert stage in ("cancelled","funded")
    tables=("pays","payment_attempts","service_operations","wallet_entries")
    sequence={t:int(sql(f"SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{t}'")) for t in tables}
    owner=int(sql(f"SELECT id FROM users WHERE userid={uid}"))
    pid=sequence["pays"];op=sequence["service_operations"]
    # Use the same minimal retained quote shape as the Planning fixture.
    payload='{"request":{"kind":"BUY","plan_id":7,"price":100,"quantity":1,"server_id":2,"order_id":0}}'
    debit=None
    if stage=="funded":
        debit=sequence["wallet_entries"]
        sql(f"""INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at)
            VALUES({debit},'service_debit','{op}',0,{owner},{uid},-100,1100,1000,0,NOW(6))""")
    sql(f"""INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,quote_payload,quote_sha256,price_toman,stage,debit_entry_id,reserved_count,created_at,updated_at)
        VALUES({op},'checkout','{pid}',{owner},{uid},'BUY','{payload}',SHA2('{payload}',256),100,'{stage}',{debit if debit is not None else 'NULL'},{int(stage=="funded")},FROM_UNIXTIME({request_at}),NOW(6))""")
    sql(f"""INSERT INTO pays(id,hash_id,user_id,type,plan_id,server_id,price,request_date,state,checkout_operation_id)
        VALUES({pid},'settled-fixture-{pid}',{uid},'BUY_SUB',7,2,100,{request_at},'pending',{op})""")
    aid,credit=retained_settled_attempt(sql,pid,op,now,"funded" if stage=="funded" else "request_invalidated")
    try:
        yield pid,op,aid
    finally:
        sql(f"DELETE FROM payment_attempts WHERE id={aid}; DELETE FROM pays WHERE id={pid}; DELETE FROM service_operations WHERE id={op}; "
            f"DELETE FROM wallet_entries WHERE id IN ({credit}{','+str(debit) if debit is not None else ''}); "+
            "; ".join(f"ALTER TABLE {t} AUTO_INCREMENT={n}" for t,n in sequence.items()))
