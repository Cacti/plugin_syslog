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
"""Build an Arista recommendation catalogue from an EOS System Message Guide PDF you supply.

Source: Arista's "EOS System Message Guide" (SysMsgGuide.pdf), for example the guide for
Software Release 4.15.3F (December 3, 2015). Arista distributes the guide from its
login-protected software download portal (https://www.arista.com/en/support/software-download;
see https://www.arista.com/en/um-eos/eos-system-event-logging), so this script does not
download anything: sign in with your own Arista account, save the guide, and pass it with
--pdf. --pdf may be given more than once (for example two releases of the guide); a message
found in an earlier file wins. Requires pdfminer.six.

The guide has one section per facility ("2.1 AAA Messages") and, for each message, the
mnemonic and message text followed by "Severity:", "Explanation:" and "Recommended Action:".
Each message becomes the identifier %FACILITY-<severity>-MNEMONIC, as it appears in syslog,
for example "%LINEPROTO-5-UPDOWN" from
  Nov 20 17:01:02 leaf1 Ebra: %LINEPROTO-5-UPDOWN: Line protocol on Interface Ethernet1, changed state to down
The severity word maps to RFC 5424: Emergency 0, Alert 1, Critical 2, Error 3, Warning 4,
Notice 5, Info 6, Debug 7. The texts are kept as published (with %s/%d placeholders), apart
from typographic repairs:
  - the PDF draws the underscores of mnemonics as rules rather than characters; they are
    restored from the gaps between the letters (pdfminer.six character positions), while
    kerning gaps ("W ARM", "DELA Y") are closed;
  - words hyphenated at a line break are rejoined when the unhyphenated word occurs
    elsewhere in the guide or neither half does, otherwise the hyphen is kept;
  - ligatures are expanded, curly quotes straightened, and the guide's "¿"/"¡" (its font's
    rendering of ">" and "<") restored.

Known gaps: only EOS messages that are in the guide you supply are included (the 4.15 guide
predates later releases' messages; CloudVision and other non-EOS messages are not covered).
Some mnemonics that look truncated are reproduced as published (for example under VRRP), and
a few entries have an empty explanation. --limit stops after that many PDF pages per file.

Usage:
  contrib/recommendations/vendors/collect_arista.py --pdf SysMsgGuide.pdf -o /some/dir/arista.json.gz
"""

import collections
import os
import re
import sys
import unicodedata

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import collector  # noqa: E402

LABELS = {'severity': 'severity', 'explanation': 'explanation', 'recommended action': 'recommended_action'}
SECTION = re.compile(r'^\d+\.\d+\s+(\S+)\s+Messages$')
RELEASE = re.compile(r'Software Release\s+(\S+)')
# A gap wider than this (in points, for 10 pt text) between two letters of a mnemonic is an underscore.
UNDERSCORE_GAP = 1.5


def extra(parser):
    parser.add_argument('--pdf', action='append', required=True, metavar='FILE',
                        help='EOS System Message Guide PDF saved from Arista\'s support portal (may be repeated)')
    parser.add_argument('--reference', default='',
                        help='URL to record as each message\'s reference, e.g. where you obtained the guide')


def typography(text):
    text = unicodedata.normalize('NFKC', text)

    text = text.replace('\u201c', '"').replace('\u201d', '"')

    # The guide's font encoding prints ">" and "<" as inverted question and exclamation marks.
    return text.replace('\u2019', "'").replace('\u2018', "'").replace('\u00bf', '>').replace('\u00a1', '<')


def lines(path, limit):
    """Yield (page number, characters) for each text line of the PDF, top to bottom.

    Each character is a dict with its text, font flags and horizontal position; spaces that
    pdfminer inferred between words are kept as ' ' without a position.
    """
    from pdfminer.high_level import extract_pages
    from pdfminer.layout import LTChar, LTTextContainer, LTTextLine

    def walk(element):
        for child in element:
            if isinstance(child, LTTextLine):
                yield child
            elif isinstance(child, LTTextContainer):
                yield from walk(child)

    for number, page in enumerate(extract_pages(path, maxpages=limit or 0), 1):
        found = []

        for line in walk(page):
            chars = []

            for item in line:
                if isinstance(item, LTChar):
                    font = item.fontname.split('+')[-1]
                    chars.append({'bold': 'Medi' in font or 'Bold' in font, 'slant': 'Slant' in font or 'Ital' in font,
                                  'text': item.get_text(), 'x0': item.x0, 'x1': item.x1, 'size': item.size})
                elif item.get_text() == ' ':
                    chars.append({'bold': chars[-1]['bold'] if chars else False, 'slant': False, 'text': ' ',
                                  'x0': None, 'x1': None, 'size': 0})

            if chars:
                found.append((-round(line.y1), line.x0, chars))

        for _, _, chars in sorted(found, key=lambda item: (item[0], item[1])):
            yield number, chars


def plain(chars):
    return typography(''.join(c['text'] for c in chars)).strip()


def token(chars):
    """Rebuild an identifier part: rules drawn for underscores leave wide gaps, kerning leaves none."""
    letters = [c for c in chars if c['x0'] is not None and not c['text'].isspace()]
    out = []

    for i, c in enumerate(letters):
        if i and c['x0'] - letters[i - 1]['x1'] > UNDERSCORE_GAP * c['size'] / 10.0:
            out.append('_')
        out.append(c['text'])

    return typography(''.join(out)).strip()


def split_label(chars):
    """Split a line that starts with bold text up to a colon into (bold chars, rest text), else None."""
    bold = []

    for i, c in enumerate(chars):
        if c['bold']:
            bold.append(c)
            continue

        rest = plain(chars[i:])

        if rest.startswith(':') and bold:
            return bold, rest[1:].strip()

        return None

    return None


def join(parts, words):
    """Join wrapped lines, repairing words hyphenated at a line break.

    The hyphen is dropped when the whole word occurs in the guide, or when neither half occurs
    anywhere else (as in "Regen-erating"); otherwise it is kept ("non-routed").
    """
    text = ''

    for part in parts:
        part = part.strip()

        if not part:
            continue

        match = re.search(r'([A-Za-z]+)-$', text)
        first = re.match(r'[A-Za-z]+', part)

        if match and first:
            head, tail = match.group(1).lower(), first.group(0).lower()

            if words[head + tail] or (words[head] < 2 and words[tail] < 2):
                text = text[:-1] + part
            else:
                text += part
        else:
            text = (text + ' ' + part) if text else part

    return collector.clean(text)


def parse(path, limit, reference):
    entries, words, facility, current, field = [], collections.Counter(), None, None, None
    release = ''

    for page, chars in lines(path, limit):
        text = plain(chars)

        if page == 1 and not release:
            match = RELEASE.search(text)
            release = match.group(1) if match else ''

        size = max(c['size'] for c in chars)

        if all(c['slant'] or c['text'].isspace() for c in chars) or text == 'EOS User Manual' or text.isdigit():
            continue

        words.update(w.lower() for w in re.findall(r'[A-Za-z]+', text))

        if size > 12:
            match = SECTION.match(text)

            if match:
                facility = match.group(1).upper()
            current, field = None, None
            continue

        label = split_label(chars)

        if label:
            name = plain(label[0]).lower()

            if name in LABELS and current is not None:
                field = LABELS[name]
                current[field] = [label[1]]
                continue

            if name not in LABELS and facility:
                current = {'facility': facility, 'mnemonic': token(label[0]), 'message': [label[1]],
                           'severity': [], 'explanation': [], 'recommended_action': []}
                entries.append(current)
                field = 'message'
                continue

        if current is not None and field:
            current[field].append(text)

    records = []

    for entry in entries:
        severity = collector.severity(join(entry['severity'], words))
        records.append({
            'identifier': '%%%s-%s-%s' % (entry['facility'], '' if severity is None else severity, entry['mnemonic']),
            'component': entry['facility'],
            'severity': severity,
            'message': join(entry['message'], words),
            'explanation': join(entry['explanation'], words),
            'recommended_action': join(entry['recommended_action'], words),
            'reference': reference,
        })

    return records, release


def main():
    args = collector.arguments(__doc__.splitlines()[0], extra)
    records, releases = [], []

    for path in args.pdf:
        found, release = parse(collector.local_path(path), args.limit, args.reference)
        missing = sum(1 for r in found if r['severity'] is None)
        sys.stderr.write('arista: %d messages in %s (release %s)%s\n' % (
            len(found), path, release or 'unknown', ', %d without a severity skipped' % missing if missing else ''))
        records.extend(r for r in found if r['severity'] is not None)

        if release and release not in releases:
            releases.append(release)

    if not records:
        sys.stderr.write('arista: no messages found; is this the EOS System Message Guide?\n')
        return 1

    source = 'Arista EOS System Message Guide%s, from a copy supplied by the user' % (
        ' (EOS %s)' % ', '.join(releases) if releases else '')
    collector.write('arista', 'Arista', records, args.output, source)

    return 0


if __name__ == '__main__':
    sys.exit(main())
