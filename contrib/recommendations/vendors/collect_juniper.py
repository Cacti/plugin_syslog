#!/usr/bin/env python3
# +-------------------------------------------------------------------------+
# | Copyright (C) 2004-2026 The Cacti Group                                 |
# |                                                                         |
# | This program is free software; you can redistribute it and/or           |
# | modify it under the terms of the GNU General Public License             |
# | as published by the Free Software Foundation; either version 2          |
# | of the License, or (at your option) any later version.                  |
# |                                                                         |
# | This program is distributed in the hope that it will be useful,         |
# | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
# | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
# | GNU General Public License for more details.                            |
# +-------------------------------------------------------------------------+
"""Collect Junos system log message recommendations from the Juniper System Log Explorer.

Source: Juniper System Log Explorer, https://apps.juniper.net/syslog-explorer/ (Junos OS and Junos OS
Evolved, the releases the explorer lists, currently 22.2R1 to 26.2R1). The explorer is a public web
application; this script uses the same JSON endpoints its page script (scripts/syslog.js) calls:

  getAllReleases                                   products ("software") and their releases
  getAllMessagesForRelease/<product>/<release>/<n> message names in a release, 100 at a time from offset n
  messageDetails?msg=<NAME>                        the message's details for every product and release

The message names of the selected releases are merged, then each message's details are fetched once (one
request per message, so a full run takes a while at the polite delay -- about 7,000 messages and 3 hours with
the defaults; the page cache makes re-runs cheap and lets an interrupted run resume).

Identifier: the Junos system log tag, exactly as it appears in messages, e.g. RPD_OSPF_NBRDOWN from
"rpd[1234]: RPD_OSPF_NBRDOWN: OSPF neighbor 10.0.0.2 ... state changed from Full to Down ...".
The component is the tag's prefix (RPD, ESWD, ...). The message keeps the documented text with variables
written as [name]. The explanation is the explorer's Description (followed by its Cause when given; the
short Help text is used when there is no description) and the recommended action is its Action.

Severity: the explorer's severity word (emergency ... debug) maps to 0-7; "unknown" (common for flow and
AppTrack logs) gives no severity. When a message is documented for
several products or releases, the details of the first selected product and its newest release are used.

Selection: --product picks "Junos OS" and/or "Junos OS Evolved" (default both); --release picks releases by
name (e.g. 24.4R2) or the keywords latest, oldest or all (default: latest,oldest, i.e. the newest and the
oldest listed release of each product, which also catches messages that newer releases removed).
--limit N stops after N message detail requests.

Known gaps: only what the explorer publishes (Junos OS and Junos OS Evolved from 22.2 on; no ScreenOS,
older releases or other products); many messages have no recommended action ("None"), and some have only a
short help text. If the explorer is unavailable, the same descriptions are published in the Junos
"System Log Explorer"/System Log Messages reference on juniper.net, which this script does not parse.

Usage example:
  contrib/recommendations/vendors/collect_juniper.py -o /some/dir/juniper.json.gz
  contrib/recommendations/vendors/collect_juniper.py --product "Junos OS" --release 24.4R2 -o /some/dir/juniper.json.gz
"""

import html
import json
import os
import re
import sys
import urllib.parse

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import collector  # noqa: E402

BASE = 'https://apps.juniper.net/syslog-explorer/'
PRODUCTS = {'junos': 'Junos OS', 'junos os': 'Junos OS', 'evo': 'Junos OS Evolved', 'evolved': 'Junos OS Evolved',
            'junos os evolved': 'Junos OS Evolved'}


def extra(parser):
    parser.add_argument('--product', default='Junos OS,Junos OS Evolved',
                        help='comma-separated products: "Junos OS" (junos), "Junos OS Evolved" (evo) '
                             '(default: %(default)s)')
    parser.add_argument('--release', default='latest,oldest',
                        help='comma-separated releases (e.g. 24.4R2) or latest, oldest, all (default: %(default)s)')


def version_key(release):
    """Sort key for releases such as 22.4R3 or 23.4R2-S1."""
    return tuple(int(n) for n in re.findall(r'\d+', release))


def get_json(fetch, path):
    return json.loads(fetch.get(BASE + path, headers={'Accept': 'application/json'}))


def releases(fetch, products, wanted):
    """[(product, release)] to list, in the order given."""
    catalogue = {}

    for entry in get_json(fetch, 'getAllReleases'):
        versions = [r['releaseVersion'] for train in (entry.get('releaseList') or {}).values() for r in train]
        catalogue[entry.get('software')] = sorted(set(versions), key=version_key, reverse=True)

    chosen = []

    for product in products:
        if product not in catalogue:
            raise SystemExit('the explorer has no product %r; it lists %s' % (product, ', '.join(catalogue)))

        available = catalogue[product]

        for word in wanted:
            if word == 'all':
                picks = available
            elif word == 'latest':
                picks = available[:1]
            elif word == 'oldest':
                picks = available[-1:]
            elif word in available:
                picks = [word]
            else:
                sys.stderr.write('juniper: %s has no release %s, skipped\n' % (product, word))
                picks = []

            for release in picks:
                if (product, release) not in chosen:
                    chosen.append((product, release))

    return chosen


def message_text(text):
    text = re.sub(r'(?is)<variable>\s*(.*?)\s*</variable>', r'[\1]', text or '')

    return collector.clean(html.unescape(re.sub(r'<[^>]+>', ' ', text)))


def plain(text):
    text = collector.clean(html.unescape(re.sub(r'<[^>]+>', ' ', text or '')))

    return '' if text.lower() in ('none', 'null', 'n/a') else text


def record(name, details, products):
    """Build a record from messageDetails output: {product: {release: details}}."""
    best = None

    for product in products + sorted(p for p in details if p not in products):
        per_release = details.get(product) or {}

        if per_release:
            release = max(per_release, key=version_key)
            best = per_release[release]
            break

    if not best:
        return None

    explanation = plain(best.get('description')) or plain(best.get('help'))
    cause = plain(best.get('cause'))

    if cause and cause not in explanation:
        if explanation and explanation[-1] not in '.!?':
            explanation += '.'
        explanation = (explanation + ' ' + cause).strip()

    return {
        'identifier': best.get('name') or name,
        'component': name.split('_', 1)[0],
        'severity': collector.severity(best.get('severity')),
        'message': message_text(best.get('message')),
        'explanation': explanation,
        'recommended_action': plain(best.get('action')),
        'reference': BASE + 'messageDetails?msg=' + urllib.parse.quote(name),
    }


def main():
    args = collector.arguments(__doc__.splitlines()[0], extra)
    fetch = collector.fetcher(args, 'juniper')
    products = []

    for item in args.product.split(','):
        item = item.strip()

        if item:
            product = PRODUCTS.get(item.lower(), item)

            if product not in products:
                products.append(product)

    wanted = [w.strip() for w in args.release.split(',') if w.strip()]
    selected = releases(fetch, products, wanted)
    names = []
    seen = set()

    for product, release in selected:
        offset, before = 0, len(names)

        if args.limit and len(names) >= args.limit:
            sys.stderr.write('juniper: %s %s: skipped, --limit reached\n' % (product, release))
            continue

        while not (args.limit and len(names) >= args.limit):
            page = get_json(fetch, 'getAllMessagesForRelease/%s/%s/%d'
                            % (urllib.parse.quote(product), urllib.parse.quote(release), offset))

            if not page:
                break

            for item in page:
                name = (item.get('name') or '').strip()

                if name and name not in seen:
                    seen.add(name)
                    names.append(name)
            offset += len(page)

        sys.stderr.write('juniper: %s %s: %d messages listed, %d new\n' % (product, release, offset, len(names) - before))

    if args.limit:
        names = names[:args.limit]

    records = []

    for count, name in enumerate(names, 1):
        try:
            details = get_json(fetch, 'messageDetails?msg=' + urllib.parse.quote(name))
        except (IOError, ValueError) as e:
            sys.stderr.write('juniper: %s: %s\n' % (name, e))
            continue

        built = record(name, details or {}, products)

        if built:
            records.append(built)

        if count % 500 == 0:
            sys.stderr.write('juniper: %d/%d messages\n' % (count, len(names)))

    source = 'Juniper System Log Explorer (%s), %s' % (BASE, ', '.join('%s %s' % s for s in selected))
    collector.write('juniper', 'Juniper', records, args.output, source)

    return 0


if __name__ == '__main__':
    sys.exit(main())
