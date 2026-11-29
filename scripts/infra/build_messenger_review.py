#!/usr/bin/env python3
"""Build the cumulative Messenger review directly on the active pre-layout application."""
import argparse
import json
from pathlib import Path

from build_messenger_layout import build

APPLICATION = '9b749c0eee3f4a097c1869773e14826a05e582d1'


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    print(json.dumps(build(Path(__file__).resolve().parents[2], args.output, target_override=APPLICATION), sort_keys=True))
