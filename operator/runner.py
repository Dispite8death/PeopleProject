#!/usr/bin/env python3
"""Дочерний процесс моста; запускается оператором, не задачей Codex или Планировщика автоматически."""

import argparse
import json
from pathlib import Path
import re
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'host'))
from control_runtime import run
from local_config import config_path, load


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config', required=True)
    parser.add_argument('--run-id', required=True)
    args = parser.parse_args()
    if not re.fullmatch(r'[a-f0-9]{32}', args.run_id):
        raise OSError('invalid_operator_run_id')
    run(load(config_path(args.config)), args.run_id)


if __name__ == '__main__':
    try:
        main()
    except Exception:
        print(json.dumps({'error': 'operator_runner_failed'}))
        raise SystemExit(1)
