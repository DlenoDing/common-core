#!/usr/bin/env python3
"""Run isolated integration checks using a common-core Composer install, never an application's vendor."""
from concurrent.futures import ThreadPoolExecutor
import os
from pathlib import Path
import subprocess
import sys
import time
import uuid

root = Path(__file__).resolve().parents[2]
vendor = Path(os.getenv('CHECK_FIXTURE', root)).resolve() / 'vendor'
image = os.getenv('CHECK_IMAGE', 'registry.cn-hongkong.aliyuncs.com/dleno-server/php:alp324-php84-sw6.2.3')
network = 'cc-check-' + uuid.uuid4().hex[:10]
names = []


def docker(*args, required=True, timeout=90):
    p = subprocess.run(['docker', *args], capture_output=True, text=True, timeout=timeout)
    if required and p.returncode:
        raise RuntimeError(p.stdout + p.stderr)
    return p.stdout.strip()


def start(host, *args):
    name = network + '-' + host
    names.append(name)
    docker('run', '--name', name, '--network', network, '--network-alias', host, '-d', *args)
    return name


def wait(probe, seconds=60):
    deadline = time.monotonic() + seconds
    while not probe():
        if time.monotonic() > deadline:
            raise RuntimeError('service or event timed out')
        time.sleep(.1)


def php(script, case, seconds=35):
    return docker('exec', app, 'timeout', str(seconds), 'php', 'tests/integration/' + script + '.php', case,
                  timeout=max(90, seconds + 10))


def redis_start():
    docker('exec', '-d', redis, 'redis-server', '--save', '', '--appendonly', 'no', '--dir', '/data')
    wait(lambda: docker('exec', redis, 'redis-cli', 'ping', required=False) == 'PONG', 5)


def recovery():
    print(php('recovery', 'startup'))
    redis_start()
    reserved = lambda: docker('exec', redis, 'redis-cli', 'zcard', '{recovery}:reserved')
    with ThreadPoolExecutor(1) as pool:
        done = pool.submit(php, 'recovery', 'task')
        wait(lambda: done.done() or reserved() == '1', 15)
        if done.done():
            raise RuntimeError(done.result())
        # The second recovery runs at 8s, in the middle of a 5.3s job enqueued for t+5.
        docker('exec', redis, 'redis-cli', 'shutdown', 'save')
        wait(lambda: docker('exec', app, 'ls', '/tmp/reload-failed', required=False) != '', 6)
        redis_start()
        log = done.result()
    print(log)
    if not (log.count('reload failed') == 3 and 'third-round-restored' in log
            and all('Queue recovery failed [default/' + x + ']' in log for x in ('timeout', 'failed'))
            and all(log.count('job-' + x) == 1 for x in ('start', 'done', 'ack')) and reserved() == '0'):
        raise RuntimeError('recovery, ACK or reserved failed')
    print('Redis reserved 1 -> 0')


def wait_mysql():
    wait(lambda: 'alive' in docker('exec', mysql, 'mysqladmin', 'ping', '-h', '127.0.0.1', '-pisolated-test-only', required=False))


def numeric_shards():
    print(php('numeric', 'setup'))
    for kind in ('single', 'batch'):
        with ThreadPoolExecutor(2) as pool:
            for log in pool.map(lambda i: php('numeric', f'race-{kind}-{i}'), (1, 2)):
                print(log)
    print(php('numeric', 'verify'))
    with ThreadPoolExecutor(1) as pool:
        # Keep this PHP process alive through the second writer and MySQL restart.
        held = pool.submit(php, 'numeric', 'hold', 120)
        wait(lambda: held.done() or docker('exec', app, 'ls', '/tmp/holding', required=False) != '', 12)
        if not held.done():
            php('numeric', 'advance')
            wait(lambda: held.done() or docker('exec', app, 'ls', '/tmp/warm', required=False) != '', 12)
            docker('restart', mysql)
            wait_mysql()
            docker('exec', app, 'touch', '/tmp/reconnected')
        print(held.result())
    print(php('numeric', 'restart'))


if not (vendor / 'autoload.php').is_file():
    raise SystemExit('Install common-core dependencies first or set CHECK_FIXTURE to an installed common-core copy')
docker('network', 'create', '--internal', network)
try:
    mysql = start('mysql', '-e', 'MYSQL_ROOT_PASSWORD=isolated-test-only', '-e', 'MYSQL_DATABASE=test', os.getenv('CHECK_MYSQL', 'mysql:8.0'))
    app = start('app', '-v', f'{vendor}:/app/vendor:ro', '-v', f'{root}/src:/app/src:ro',
                '-v', f'{root}/tests:/app/tests:ro', '-w', '/app', '-e', 'ISOLATED_TEST=1', image, 'sleep', 'infinity')
    wait_mysql()
    shards = php('shards', 'setup')
    if 'Ambiguous split ID, use withTable() [task_log]' not in shards:
        raise RuntimeError(shards)
    print(shards)
    with ThreadPoolExecutor(3) as pool:
        list(pool.map(lambda _: php('shards', 'race'), range(3)))
    print(php('shards', 'verify'))
    numeric_shards()
    if '--shards' in sys.argv:
        sys.exit(0)
    rabbit = start('mqreview', '-e', 'RABBITMQ_DEFAULT_USER=review', '-e',
                   'RABBITMQ_DEFAULT_PASS=isolated-test-only', 'rabbitmq:4-alpine')
    redis = start('redis', 'redis:7.4-alpine', 'sleep', 'infinity')
    print(php('context', 'config'))
    recovery()
    wait(lambda: 'succeeded' in docker('exec', rabbit, 'rabbitmq-diagnostics', 'ping', required=False).lower())
    for case in ('confirmed', 'negative', 'exception', 'timeout', 'disabled-negative', 'disabled-exception',
                 'disabled-timeout', 'offline', 'disabled-offline', 'invalid', 'interrupt', 'redelivered'):
        if case == 'interrupt':
            result = subprocess.run(['docker', 'exec', app, 'php', 'tests/integration/rpc.php', case], timeout=12)
            if result.returncode != 137:
                raise RuntimeError('retry should have been interrupted')
            print('RPC interrupted during retry delay (expected 137)')
        else:
            result = php('rpc', case)
            if case in ('negative', 'exception', 'timeout', 'offline'):
                if f'requeuing original message [{case}]: ' not in result or '{reason}' in result:
                    raise RuntimeError(result)
            if f'RPC {case} OK' not in result:
                raise RuntimeError(result)
            print(result)
finally:
    if names:
        docker('rm', '-fv', *names, required=False)
    docker('network', 'rm', network, required=False)
