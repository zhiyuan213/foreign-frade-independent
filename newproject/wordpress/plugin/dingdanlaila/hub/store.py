"""SQLite storage for pairing and per-recipient payment notifications."""
import json
import re
import secrets
import sqlite3
import time
from contextlib import closing, contextmanager


SCHEMA = """
CREATE TABLE IF NOT EXISTS pairs (
    token TEXT PRIMARY KEY, site TEXT NOT NULL, actor TEXT NOT NULL,
    session TEXT NOT NULL, created INTEGER NOT NULL, expires INTEGER NOT NULL,
    status TEXT NOT NULL, openid TEXT, scanned INTEGER
);
CREATE TABLE IF NOT EXISTS unsubscribed (
    openid TEXT PRIMARY KEY, stamp INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS bindings (
    id INTEGER PRIMARY KEY AUTOINCREMENT, site TEXT NOT NULL, actor TEXT NOT NULL,
    openid TEXT NOT NULL, bound_at INTEGER NOT NULL, scanned INTEGER NOT NULL,
    UNIQUE(site, openid)
);
CREATE TABLE IF NOT EXISTS orders (
    site TEXT NOT NULL, order_id TEXT NOT NULL, payload TEXT NOT NULL,
    order_number TEXT NOT NULL, received INTEGER NOT NULL, PRIMARY KEY(site, order_id)
);
CREATE TABLE IF NOT EXISTS deliveries (
    id INTEGER PRIMARY KEY, site TEXT NOT NULL, order_id TEXT NOT NULL,
    binding INTEGER NOT NULL, actor TEXT, status TEXT NOT NULL, updated_at INTEGER NOT NULL,
    due INTEGER NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
    msgid TEXT UNIQUE, reason TEXT NOT NULL DEFAULT '',
    UNIQUE(site, order_id, binding)
);
CREATE INDEX IF NOT EXISTS delivery_schedule ON deliveries(status, due);
CREATE TABLE IF NOT EXISTS receipts (
    msgid TEXT PRIMARY KEY, status TEXT NOT NULL
);
"""


def _text(value, key, limit):
    if not isinstance(value, str) or not value.strip() or len(value) > limit:
        raise ValueError('invalid ' + key)
    return value


def _stamp(value):
    if value is None:
        return int(time.time())
    if type(value) is not int or not 0 < value <= 2**63 - 1:
        raise ValueError('invalid timestamp')
    return value


def _order_event(data, status_event=False):
    if not isinstance(data, dict):
        raise ValueError('invalid payment')
    order_id = _text(data.get('order_id'), 'order_id', 20)
    if not re.fullmatch(r'[1-9][0-9]{0,19}', order_id):
        raise ValueError('invalid order_id')
    currency = _text(data.get('currency'), 'currency', 3)
    if not re.fullmatch(r'[A-Z]{3}', currency):
        raise ValueError('invalid currency')
    amount = _text(data.get('amount'), 'amount', 50)
    if not re.fullmatch(r'[0-9]{1,20}(?:\.[0-9]{1,12})?', amount):
        raise ValueError('invalid amount')
    key = 'occurred_at' if status_event else 'paid_at'
    if data.get(key) is None:
        raise ValueError('missing ' + key)
    timestamp = _stamp(data[key])
    if timestamp > int(time.time()) + 300:
        raise ValueError('invalid ' + key)
    event = dict(order_id=order_id, order_number=_text(data.get('order_number'), 'order_number', 128),
                 currency=currency, amount=amount)
    event[key] = timestamp
    if status_event:
        status = data.get('order_status')
        if status not in ('pending', 'processing', 'shipped', 'completed', 'refunded'):
            raise ValueError('invalid order status')
        event['order_status'] = status
        if status == 'pending':
            if data.get('buyer_name'):
                event['buyer_name'] = _text(data['buyer_name'], 'buyer_name', 1024)
            if data.get('created_at') is not None:
                event['created_at'] = _stamp(data['created_at'])
        if status == 'refunded':
            refund_id = _text(data.get('refund_id'), 'refund_id', 20)
            if not re.fullmatch(r'[1-9][0-9]{0,19}', refund_id):
                raise ValueError('invalid refund id')
            event['refund_id'] = refund_id
        if status == 'processing':
            if data.get('created_at') is not None:
                event['created_at'] = _stamp(data['created_at'])
            if data.get('recipient'):
                event['recipient'] = _text(data['recipient'], 'recipient', 1024)
        if status == 'shipped' and data.get('quantity'):
            event['quantity'] = _text(data['quantity'], 'quantity', 32)
        if status == 'shipped':
            for field in ('carrier', 'tracking_number'):
                if data.get(field):
                    event[field] = _text(data[field], field, 512)
    return event


class BindingOwnerConflict(ValueError):
    def __init__(self):
        super().__init__('该微信已由本站另一位用户绑定，请先解除原绑定。')


class Store:
    def __init__(self, path, notifications_start_at=0, enabled_statuses=None):
        self.enabled_statuses = enabled_statuses
        self.notifications_start_at = notifications_start_at
        self.path = path
        with closing(sqlite3.connect(path, timeout=15)) as db:
            db.execute("PRAGMA journal_mode=WAL")
            db.executescript(SCHEMA)
            with db:
                db.execute("BEGIN IMMEDIATE")
                columns = {row[1] for row in db.execute("PRAGMA table_info(deliveries)")}
                if 'actor' not in columns:
                    db.execute("ALTER TABLE deliveries ADD COLUMN actor TEXT")
                    db.execute("""UPDATE deliveries SET actor=(
                                  SELECT actor FROM bindings WHERE id=deliveries.binding
                                  AND site=deliveries.site)""")

    @contextmanager
    def _transaction(self):
        with closing(sqlite3.connect(self.path, timeout=15)) as db:
            db.row_factory = sqlite3.Row
            with db:
                db.execute("BEGIN IMMEDIATE")
                yield db

    def start(self, site, actor, session):
        actor = str(actor) if type(actor) is int else actor
        _text(actor, 'actor', 128)
        _text(session, 'session', 256)
        now = int(time.time())
        token = secrets.token_urlsafe(24)
        with self._transaction() as db:
            db.execute("DELETE FROM pairs WHERE expires < ?", (now - 86400,))
            db.execute("""INSERT INTO pairs(token,site,actor,session,created,expires,status)
                          VALUES(?,?,?,?,?,?,'waiting')""", (token, site, actor, session, now, now + 600))
        return dict(token=token, expires_at=now + 600)

    def scan(self, token, openid, event_time=None):
        _text(openid, 'openid', 128)
        stamp = _stamp(event_time)
        now = int(time.time())
        with self._transaction() as db:
            db.execute("""UPDATE pairs SET openid=?, scanned=?, status='scanned'
                          WHERE token=? AND status='waiting' AND expires>? AND created<=?
                          AND NOT EXISTS (SELECT 1 FROM unsubscribed WHERE openid=? AND stamp>=?)""",
                       (openid, stamp, token, now, stamp, openid, stamp))

    @staticmethod
    def _pair(db, site, actor, session, token):
        pair = db.execute("SELECT * FROM pairs WHERE token=? AND site=? AND actor=? AND session=?",
                          (token, site, actor, session)).fetchone()
        if pair is None:
            raise ValueError('unknown pairing')
        return pair

    def pair_status(self, site, actor, session, token):
        with self._transaction() as db:
            pair = self._pair(db, site, actor, session, token)
            status = pair['status']
            if status != 'confirmed' and pair['expires'] <= int(time.time()):
                status = 'expired'
            return dict(status=status)

    def confirm(self, site, actor, session, token):
        with self._transaction() as db:
            pair = self._pair(db, site, actor, session, token)
            owner = db.execute("SELECT actor FROM bindings WHERE site=? AND openid=?",
                               (site, pair['openid'])).fetchone()
            if owner and owner['actor'] != pair['actor']:
                raise BindingOwnerConflict()
            if pair['status'] == 'confirmed':
                return dict(status='confirmed')
            now = int(time.time())
            if pair['status'] != 'scanned' or pair['expires'] <= now:
                raise ValueError('pairing is unavailable')
            db.execute("""INSERT INTO bindings(site,actor,openid,bound_at,scanned) VALUES(?,?,?,?,?)
                          ON CONFLICT(site,openid) DO UPDATE SET scanned=max(scanned,excluded.scanned)""",
                       (site, actor, pair['openid'], now, pair['scanned']))
            db.execute("UPDATE pairs SET status='confirmed' WHERE token=?", (token,))
            return dict(status='confirmed')

    def bindings(self, site):
        with self._transaction() as db:
            rows = db.execute("SELECT id,actor,bound_at FROM bindings WHERE site=? ORDER BY id", (site,))
            return dict(items=[dict(row) for row in rows])

    def remove(self, site, id):
        if isinstance(id, str) and re.fullmatch(r'[1-9][0-9]{0,18}', id):
            id = int(id)
        if type(id) is not int or not 0 < id <= 2**63 - 1:
            raise ValueError('invalid binding id')
        with self._transaction() as db:
            if not db.execute("DELETE FROM bindings WHERE site=? AND id=?", (site, id)).rowcount:
                raise ValueError('unknown binding')
            db.execute("""UPDATE deliveries SET status='cancelled',updated_at=?
                          WHERE binding=? AND status IN ('queued','retry')""", (int(time.time()), id))
            return dict(status='removed')

    def unsubscribe(self, openid, event_time=None):
        stamp = _stamp(event_time)
        with self._transaction() as db:
            db.execute("""INSERT INTO unsubscribed VALUES(?,?) ON CONFLICT(openid)
                          DO UPDATE SET stamp=max(stamp,excluded.stamp)""", (openid, stamp))
            db.execute("""UPDATE pairs SET status='expired' WHERE openid=?
                          AND scanned<=? AND status='scanned'""", (openid, stamp))
            db.execute("""UPDATE deliveries SET status='cancelled',updated_at=?
                          WHERE status IN ('queued','retry') AND binding IN
                          (SELECT id FROM bindings WHERE openid=? AND scanned<=?)""",
                       (int(time.time()), openid, stamp))
            db.execute("DELETE FROM bindings WHERE openid=? AND scanned<=?", (openid, stamp))

    def paid(self, site, event):
        return self.record_event(site, event, status_event=False)

    def record_event(self, site, event, status_event=True):
        event = _order_event(event, status_event)
        event_key = event.get('refund_id', event['order_id'])
        if status_event:
            event_key += ':' + event['order_status']
        stamp = event['occurred_at'] if status_event else event['paid_at']
        eligible = self.notifications_start_at is not None and stamp >= self.notifications_start_at
        if self.enabled_statuses is not None and event.get('order_status', 'processing') not in self.enabled_statuses:
            eligible = False
        if isinstance(self.enabled_statuses, dict):
            eligible = eligible and stamp >= self.enabled_statuses.get(event.get('order_status', 'processing'), 0)
        if status_event and not eligible:
            return dict(status='accepted')
        now = int(time.time())
        with self._transaction() as db:
            added = db.execute("INSERT OR IGNORE INTO orders VALUES(?,?,?,?,?)",
                               (site, event_key, json.dumps(event, ensure_ascii=False),
                                event['order_number'], now)).rowcount
            if added and eligible:
                db.execute("""INSERT INTO deliveries(site,order_id,binding,actor,status,updated_at,due)
                              SELECT site,?,id,actor,'queued',?,? FROM bindings WHERE site=? AND bound_at<?""",
                           (event_key, now, now, site, stamp))
            return dict(status='accepted' if added else 'duplicate')

    @staticmethod
    def _expire_claims(db, now):
        # A worker crash can occur after WeChat accepted a request.
        db.execute("""UPDATE deliveries SET status='unknown',updated_at=?,reason='worker timeout'
                      WHERE status='sending' AND due<=?""", (now, now))

    def deliveries(self, site):
        with self._transaction() as db:
            self._expire_claims(db, int(time.time()))
            rows = db.execute("""SELECT o.order_number,substr(o.order_id,instr(o.order_id,':')+1) AS event_code,coalesce(d.status,'no_recipients') AS status,
                                 coalesce(d.updated_at,o.received) AS updated_at,
                                 d.actor,d.msgid,coalesce(d.reason,'') AS reason
                                 FROM orders o LEFT JOIN deliveries d
                                 ON d.site=o.site AND d.order_id=o.order_id WHERE o.site=?
                                 ORDER BY updated_at DESC,d.id DESC LIMIT 100""", (site,))
            return dict(items=[dict(row) for row in rows])

    def claim(self):
        with self._transaction() as db:
            now = int(time.time())
            self._expire_claims(db, now)
            row = db.execute("""SELECT d.id,d.site,b.openid,o.payload FROM deliveries d
                                JOIN bindings b ON b.id=d.binding AND b.site=d.site
                                JOIN orders o ON o.site=d.site AND o.order_id=d.order_id
                                WHERE d.status IN ('queued','retry') AND d.due<=?
                                ORDER BY d.due,d.id LIMIT 1""", (now,)).fetchone()
            if row is None:
                return None
            db.execute("""UPDATE deliveries SET status='sending',updated_at=?,due=?,attempts=attempts+1
                          WHERE id=?""", (now, now + 300, row['id']))
            return dict(id=row['id'], site=row['site'], openid=row['openid'], event=json.loads(row['payload']))

    def can_send(self, id):
        with self._transaction() as db:
            now = int(time.time())
            self._expire_claims(db, now)
            job = db.execute("""SELECT b.id AS active FROM deliveries d LEFT JOIN bindings b
                                ON b.id=d.binding AND b.site=d.site
                                WHERE d.id=? AND d.status='sending'""", (id,)).fetchone()
            if job is None:
                return False
            if job['active'] is not None:
                return True
            db.execute("UPDATE deliveries SET status='cancelled',updated_at=? WHERE id=?", (now, id))
            return False

    def finish(self, id, status, msgid=None, reason=''):
        if status not in ('accepted', 'retry', 'unknown', 'failed'):
            raise ValueError('invalid send result')
        now = int(time.time())
        with self._transaction() as db:
            task = db.execute("SELECT binding,attempts,status FROM deliveries WHERE id=?", (id,)).fetchone()
            if task is None:
                raise ValueError('unknown delivery')
            # A late acceptance can resolve an unknown send. It must never schedule another send.
            late_acceptance = task['status'] == 'unknown' and status == 'accepted'
            if task['status'] != 'sending' and not late_acceptance:
                return
            due = now
            if status == 'retry':
                if not db.execute("SELECT 1 FROM bindings WHERE id=?", (task['binding'],)).fetchone():
                    status = 'cancelled'
                elif task['attempts'] >= 8:
                    status = 'failed'
                else:
                    due += min(3600, 15 * 2 ** (task['attempts'] - 1))
            if msgid is not None and status == 'accepted':
                receipt = db.execute("SELECT status FROM receipts WHERE msgid=?", (str(msgid),)).fetchone()
                if receipt:
                    status = receipt['status']
            db.execute("UPDATE deliveries SET status=?,msgid=?,updated_at=?,due=?,reason=? WHERE id=?",
                       (status, msgid, now, due, str(reason)[:256], id))

    def receipt(self, msgid, success):
        msgid = _text(str(msgid) if msgid is not None else '', 'msgid', 128)
        status = 'delivered' if success else 'failed'
        with self._transaction() as db:
            first = db.execute("INSERT OR IGNORE INTO receipts VALUES(?,?)", (msgid, status)).rowcount
            if first:
                db.execute("""UPDATE deliveries SET status=?,updated_at=?
                              WHERE msgid=? AND status='accepted'""", (status, int(time.time()), msgid))
