"""Week 16 monitor (Week 17: start-up grace for the scheduler; unreadable background state points to R2): turns the health signals and the structured log into alerts with an owner and a first action.

  python scripts/deploy/monitor.py [--instance prod|staging] [--interval 5] [--duration seconds] [--out file.jsonl]

Every interval it probes liveness (/up), readiness (/api/health) and the background-worker signal
(/api/health/workers; "not available" on releases without it), and reads the new lines of Laravel's
structured log. Thresholds, owners and actions are the table in docs/week16/MONITORING.md (first written
in WORKLOAD_MODELS.md §6). An alert is raised once when a condition starts and "resolved" when it ends.
Python standard library only; Ctrl-C stops it.
"""
import datetime as dt
import json
import os
import sys
import threading
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import ops  # noqa: E402

RULES = {
    'liveness': ('Operator', '/up is not answering: check that Apache is running; restart it (RECOVERY.md, R1).'),
    'readiness': ('Operator', '/api/health is not ready: check MySQL; then the database settings (RECOVERY.md, R2).'),
    'queue': ('Operator', 'Jobs are waiting: check the queue worker; restart it (RECOVERY.md, R3).'),
    'scheduler': ('Operator', 'The scheduler has not ticked: restart schedule:work (RECOVERY.md, R4).'),
    # Week 17 (TC-25): background state unreadable means the database is the first suspect, not the worker.
    'background': ('Operator', 'Background state cannot be read: check MySQL and the database settings first (RECOVERY.md, R2).'),
    'errors': ('Developer', 'More than 5 ERROR entries in one minute: read them by correlation ID in the log.'),
    'latency': ('Developer', 'Server time p95 over 1,000 ms in two windows in a row: compare with the result sheet; check CPU.'),
    'review': ('Supervisor', 'A summary run was routed to manual review: open Automation > Review queue in the web app.'),
}
FAILS_TO_ALERT = 2          # probes in a row
ERRORS_PER_MINUTE = 5
# Week 17 (TC-25): a fresh start has no scheduler tick yet; do not alarm on the scheduler until it has been seen
# ticking once, or this many seconds have passed since the monitor started.
SCHEDULER_GRACE_SECONDS = 120
LATENCY_MS, LATENCY_WINDOW, LATENCY_WINDOWS = 1000, 30, 2


def now_iso():
    return dt.datetime.now().astimezone().isoformat(timespec='milliseconds')


class Monitor:
    def __init__(self, instance='prod', interval=5.0, out=None, echo=True, log_path=None):
        self.interval, self.echo = interval, echo
        self.out = open(out, 'a', encoding='utf-8') if out else None
        self.log_path = log_path or ops.settings(instance)['DOTS_LOG_PATH']
        self.log_pos = os.path.getsize(self.log_path) if os.path.exists(self.log_path) else 0
        self.fails = {k: 0 for k in ('liveness', 'readiness', 'queue', 'scheduler', 'background')}
        self.started, self.scheduler_seen_ok = time.time(), False
        self.active = set()
        self.errors = []            # timestamps of ERROR entries
        self.window, self.window_start, self.slow_windows = [], time.time(), 0
        self.events = []            # everything written, for the runners
        self.lock = threading.Lock()

    def emit(self, kind, signal, detail):
        owner, action = RULES[signal]
        e = {'at': now_iso(), 'type': kind, 'signal': signal, 'detail': detail}
        if kind == 'ALERT':
            e.update({'owner': owner, 'action': action})
        with self.lock:
            self.events.append(e)
            if self.out:
                self.out.write(json.dumps(e) + '\n')
                self.out.flush()
        if self.echo:
            extra = f' | owner {owner} | {action}' if kind == 'ALERT' else ''
            print(f'{e["at"][11:23]} {kind:8} {signal:9} {detail}{extra}', flush=True)

    def condition(self, signal, bad, detail):
        if bad and signal not in self.active:
            self.active.add(signal)
            self.emit('ALERT', signal, detail)
        elif not bad and signal in self.active:
            self.active.discard(signal)
            self.emit('RESOLVED', signal, detail)

    def probe(self):
        up, _ = ops.get('/up', timeout=3)
        ready, _ = ops.get('/api/health', timeout=3)
        wstatus, wbody = ops.get('/api/health/workers', timeout=3)
        sample = {'at': now_iso(), 'type': 'PROBE', 'up': up, 'health': ready, 'workers': wstatus}
        self.fails['liveness'] = self.fails['liveness'] + 1 if up != 200 else 0
        self.fails['readiness'] = self.fails['readiness'] + 1 if ready != 200 else 0
        if wstatus in (200, 503):
            try:
                w = json.loads(wbody)
            except ValueError:
                w = {}
            sample.update({'queue': w.get('queue'), 'scheduler': w.get('scheduler')})
            unknown = w.get('status') == 'unknown'
            self.fails['background'] = self.fails['background'] + 1 if unknown else 0
            self.scheduler_seen_ok = self.scheduler_seen_ok or w.get('scheduler') == 'ok'
            in_grace = not self.scheduler_seen_ok and time.time() - self.started < SCHEDULER_GRACE_SECONDS
            self.fails['queue'] = self.fails['queue'] + 1 if w.get('queue') == 'stalled' else 0
            self.fails['scheduler'] = self.fails['scheduler'] + 1 if w.get('scheduler') == 'stalled' and not in_grace else 0
        else:
            sample['workersSignal'] = 'not available' if wstatus == 404 else wstatus
        with self.lock:
            self.events.append(sample)
            if self.out:
                self.out.write(json.dumps(sample) + '\n')
        for signal, label in (('liveness', f'/up {up}'), ('readiness', f'/api/health {ready}'),
                              ('queue', f'queue {sample.get("queue")}'), ('scheduler', f'scheduler {sample.get("scheduler")}'),
                              ('background', f'workers signal {sample.get("queue")}/{sample.get("scheduler")}')):
            self.condition(signal, self.fails[signal] >= FAILS_TO_ALERT, label)

    def read_log(self):
        if not os.path.exists(self.log_path):
            return
        size = os.path.getsize(self.log_path)
        if size < self.log_pos:
            self.log_pos = 0            # log replaced
        with open(self.log_path, encoding='utf-8', errors='replace') as f:
            f.seek(self.log_pos)
            chunk = f.read()
            self.log_pos = f.tell()
        t = time.time()
        for line in chunk.splitlines():
            try:
                e = json.loads(line)
            except ValueError:
                continue
            if e.get('level') == 'ERROR':
                self.errors.append(t)
            if e.get('event') == 'job.routed_to_manual_review':
                self.emit('ALERT', 'review', f'{e.get("businessDate", "")} {e.get("msg", "")}'.strip())
            if e.get('event') == 'http.request' and isinstance(e.get('durationMs'), int):
                self.window.append(e['durationMs'])
        self.errors = [x for x in self.errors if x > t - 60]
        self.condition('errors', len(self.errors) > ERRORS_PER_MINUTE, f'{len(self.errors)} ERROR entries in the last minute')
        if t - self.window_start >= LATENCY_WINDOW:
            if self.window:
                s = sorted(self.window)
                p95 = s[int(0.95 * (len(s) - 1))]
                self.slow_windows = self.slow_windows + 1 if p95 > LATENCY_MS else 0
                self.condition('latency', self.slow_windows >= LATENCY_WINDOWS, f'server p95 {p95} ms over {len(s)} requests')
            self.window, self.window_start = [], t

    def run(self, stop=None, duration=None):
        stop = stop or threading.Event()
        end = time.time() + duration if duration else None
        while not stop.is_set() and (end is None or time.time() < end):
            started = time.time()
            self.probe()
            self.read_log()
            stop.wait(max(0.0, self.interval - (time.time() - started)))


def main(argv):
    opts = dict(zip(argv[1::2], argv[2::2]))
    m = Monitor(opts.get('--instance', 'prod'), float(opts.get('--interval', 5)), opts.get('--out'))
    print(f'Monitoring https://localhost:8443 every {m.interval:g} s; log {m.log_path}. Ctrl-C to stop.', flush=True)
    try:
        m.run(duration=float(opts['--duration']) if '--duration' in opts else None)
    except KeyboardInterrupt:
        pass


if __name__ == '__main__':
    main(sys.argv)
