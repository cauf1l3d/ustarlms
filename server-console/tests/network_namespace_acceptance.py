"""Exercise the generated firewall on two isolated CI network namespaces."""

import os
from pathlib import Path
import selectors
import subprocess
import sys
import uuid

BACKEND = Path(__file__).resolve().parents[1] / 'backend'
sys.path.insert(0, str(BACKEND))
from ustar_console.academy_access import canonical, render, revision


SERVER = """
import select, socket
listeners = []
for family, protocol, port in [
    (socket.AF_INET, socket.SOCK_STREAM, 443),
    (socket.AF_INET6, socket.SOCK_STREAM, 443),
    (socket.AF_INET, socket.SOCK_STREAM, 8443),
    (socket.AF_INET, socket.SOCK_DGRAM, 443),
]:
    handle = socket.socket(family, protocol)
    if family == socket.AF_INET6:
        handle.setsockopt(socket.IPPROTO_IPV6, socket.IPV6_V6ONLY, 1)
    handle.bind(('::' if family == socket.AF_INET6 else '0.0.0.0', port))
    if protocol == socket.SOCK_STREAM:
        handle.listen()
    listeners.append(handle)
print('ready', flush=True)
while True:
    for handle in select.select(listeners, [], [], 4)[0]:
        if handle.type == socket.SOCK_STREAM:
            handle.accept()[0].close()
        else:
            data, peer = handle.recvfrom(1024)
            handle.sendto(data, peer)
"""
CLIENT = """
import socket, sys
address, port, protocol = sys.argv[1:]
port = int(port)
try:
    if protocol == 'tcp':
        with socket.create_connection((address, port), timeout=.6):
            pass
    else:
        with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as sock:
            sock.settimeout(.6)
            sock.sendto(b'isolated fixture', (address, port))
            assert sock.recv(256) == b'isolated fixture'
except OSError:
    raise SystemExit(4)
"""


def run(*args, raw=None):
    result = subprocess.run(args, input=raw, capture_output=True, check=False, timeout=8)
    if result.returncode:
        raise RuntimeError(result.stderr.decode(errors='replace'))
    return result


def main():
    if os.geteuid() != 0 or os.environ.get('GITHUB_ACTIONS') != 'true':
        raise SystemExit('Run only in the privileged GitHub Actions fixture.')
    suffix = uuid.uuid4().hex[:6]
    left, right = ('ustar-access-' + suffix + side for side in ('s', 'c'))
    vleft, vright = ('un' + suffix + side for side in ('s', 'c'))
    worker = None
    namespaces = []

    def netns(name, *args, raw=None):
        return run('/usr/sbin/ip', 'netns', 'exec', name, *args, raw=raw)

    def connect(ip, port, expect, protocol='tcp'):
        result = subprocess.run(['/usr/sbin/ip', 'netns', 'exec', right, sys.executable, '-c', CLIENT,
                                 ip, str(port), protocol], capture_output=True, timeout=4)
        assert result.returncode == (0 if expect else 4), (ip, port, protocol, result.returncode)

    def nft(*args, raw=None):
        return netns(left, '/usr/sbin/nft', *args, raw=raw)

    try:
        for namespace in (left, right):
            run('/usr/sbin/ip', 'netns', 'add', namespace)
            namespaces.append(namespace)
        run('/usr/sbin/ip', 'link', 'add', vleft, 'netns', left,
            'type', 'veth', 'peer', 'name', vright, 'netns', right)
        for ns, iface, index in ((left, vleft, 1), (right, vright, 2)):
            netns(ns, '/usr/sbin/ip', 'link', 'set', 'lo', 'up')
            netns(ns, '/usr/sbin/ip', 'link', 'set', iface, 'up')
            netns(ns, '/usr/sbin/ip', 'address', 'add', f'192.0.2.{index}/24', 'dev', iface)
            netns(ns, '/usr/sbin/ip', '-6', 'address', 'add', f'2001:db8:1::{index}/64', 'dev', iface, 'nodad')
        worker = subprocess.Popen(['/usr/sbin/ip', 'netns', 'exec', left, sys.executable, '-c', SERVER],
                                  stdout=subprocess.PIPE)
        with selectors.DefaultSelector() as selector:
            selector.register(worker.stdout, selectors.EVENT_READ)
            assert selector.select(5) and worker.stdout.readline().strip() == b'ready'
        nft('add', 'table', 'inet', 'unrelated_fixture')
        denied = canonical({'mode': 'restricted', 'allow': ['192.0.2.0/24', '2001:db8:1::/64'],
                            'deny': ['192.0.2.2']})
        rules = render(denied, None)
        nft('--check', '-f', '-', raw=rules)
        nft('-f', '-', raw=rules)
        assert ('ustar-console-academy-' + revision(denied)).encode() in nft(
            '-j', 'list', 'table', 'inet', 'ustar_academy_access').stdout
        assert netns(left, sys.executable, '-c', 'import sys; sys.path.insert(0, sys.argv[1]); '
                     'from ustar_console.academy_access import active_revision; print(active_revision())',
                     str(BACKEND)).stdout.decode().strip() == revision(denied)
        connect('192.0.2.1', 443, False)
        connect('2001:db8:1::1', 443, True)
        connect('192.0.2.1', 8443, True)
        connect('192.0.2.1', 443, True, 'udp')
        restricted = canonical({'mode': 'restricted', 'allow': ['192.0.2.2'], 'deny': []})
        nft('-f', '-', raw=render(restricted, revision(denied)))
        connect('192.0.2.1', 443, True)
        connect('2001:db8:1::1', 443, False)
        nft('-f', '-', raw=render({'mode': 'open', 'allow': [], 'deny': []}, revision(restricted)))
        connect('2001:db8:1::1', 443, True)
        nft('list', 'table', 'inet', 'unrelated_fixture')
        print('ACADEMY_IP_NAMESPACE=PASS')
    finally:
        if worker is not None:
            worker.terminate()
            worker.wait(timeout=5)
        for namespace in reversed(namespaces):
            run('/usr/sbin/ip', 'netns', 'delete', namespace)


if __name__ == '__main__':
    main()
