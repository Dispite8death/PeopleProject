#!/usr/bin/env python3
"""Run only the privileged ICMP traceroute and source sanity checks.

All collection, privacy and output handling lives in network-diagnostics.py.
"""
from pathlib import Path
import runpy
import sys


if __name__ == '__main__':
    collector = Path(__file__).resolve().with_name('network-diagnostics.py')
    sys.argv = [str(collector), '--icmp-only', '--sudo-icmp', *sys.argv[1:]]
    runpy.run_path(str(collector), run_name='__main__')
