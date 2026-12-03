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
"""Build a Huawei recommendation catalogue from CloudEngine and S-series Log References saved from support.huawei.com.

Sources, in order of precedence (an identifier found in an earlier document wins):

1. CloudEngine S16700 Log Reference, V600R024C10 (VRP8)
   https://support.huawei.com/enterprise/en/doc/EDOC1100459363
2. CloudEngine 9800, 8800, and 6800 Log Reference, V300R026C00 (VRP8)
   https://support.huawei.com/enterprise/en/doc/EDOC1100613732
3. S1720, S2700, S5700, and S6720 Log Reference, V200R011C10 (VRP5)
   https://support.huawei.com/enterprise/en/doc/EDOC1000178180
Other Huawei Log References in the same format can be added; they come after these three.

Getting the documents: support.huawei.com's robots.txt disallows every path for
all robots except named search engines ("User-agent: *  Disallow: /"), and its
document pages are rendered by JavaScript, so this collector does not fetch
anything. It checks robots.txt once, to report the current policy, and reads
documents that you saved with a browser (--from DIR, required):

  For each document above, open its URL in a browser while signed in or not
  (the Log References are public) and either
  a. use the page's Download button and save the offline package: a .zip
     (HTML/HedEx; keep it zipped or unzip it), a .chm (unpack it first, for
     example with "7z x FILE.chm -oDIR/EDOC..."), or a .pdf; or
  b. open each log or module topic and use "Save Page As..." (HTML), which keeps
     the page URL for the record's reference.
  Put each document's files in a subdirectory named after its document ID:
    DIR/EDOC1100459363/..., DIR/EDOC1100613732/..., DIR/EDOC1000178180/...
  Files outside such a subdirectory are treated as one more, lowest-precedence
  document. .html/.htm/.xhtml files, .zip archives of them, and .pdf files are read.

Identifier: %01MODULE/SEVERITY/MNEMONIC, the log name after the "%%" of the
syslog line, with the mnemonic's case as documented:
  "... HUAWEI %%01CLI/5/LOGIN(l):CID=...;VTY0 login ..." gives %01CLI/5/LOGIN.
Severity: the level in the log name (0-7, already RFC 5424).
Fields: message = the Message section; explanation = the Description, followed by
"Possible causes: " and the Possible Causes section; recommended_action = the
Procedure, with numbered steps; component = the module.

Filtering and gaps: the WLAN and PKI modules of the two VRP8 documents are skipped;
log names whose mnemonic contains a space (FECD/5/PARITY ERROR) are skipped; within
a document the first variant of a log name is kept. Lines with a log format version
other than %%01 will not match. The parser follows the Log References' topic
structure (log name title, then Message / Description / Parameters / Possible
Causes / Procedure sections); pages that render these differently may need the
section names in SECTIONS extended.

Usage:
  contrib/recommendations/vendors/collect_huawei.py -o /some/dir/huawei.json.gz --from ~/Downloads/huawei-log-references
"""

import html
import html.parser
import io
import os
import re
import sys
import zipfile

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import collector  # noqa: E402

DOCUMENTS = [
    ('EDOC1100459363', 'CloudEngine S16700 Log Reference V600R024C10', True),
    ('EDOC1100613732', 'CloudEngine 9800, 8800, and 6800 Log Reference V300R026C00', True),
    ('EDOC1000178180', 'S1720, S2700, S5700, and S6720 Log Reference V200R011C10', False),
]
VRP8_SKIP = {'WLAN', 'PKI'}
DOC_URL = 'https://support.huawei.com/enterprise/en/doc/%s'

# Optional chapter numbering, MODULE/LEVEL/MNEMONIC, optional "(l)"-style suffix.
LOG_NAME = re.compile(r'^(?:\d+(?:\.\d+)*\s+)?([A-Za-z0-9][A-Za-z0-9_-]*)/([0-7])/([A-Za-z0-9_][A-Za-z0-9_ .-]*?)'
                      r'(?:\s*\([a-z]\))?$')
SECTIONS = {
    'message': 'message', 'log message': 'message', 'log format': 'message',
    'description': 'description', 'log meaning': 'description', 'meaning': 'description',
    'parameters': 'parameters', 'log parameters': 'parameters', 'parameter': 'parameters',
    'possible causes': 'causes', 'possible cause': 'causes', 'cause': 'causes', 'causes': 'causes',
    'procedure': 'procedure', 'handling procedure': 'procedure', 'recommended action': 'procedure',
    'impact on the system': 'impact', 'impact': 'impact', 'example': 'example', 'related topics': 'related',
}
BLOCK = {'p', 'div', 'li', 'tr', 'td', 'th', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'br', 'pre', 'dt', 'dd', 'title',
         'section', 'table', 'ul', 'ol', 'dl', 'caption'}


def extra(parser):
    parser.add_argument('--from', dest='source_dir',
                        help='directory with the Log References saved from support.huawei.com (see the docstring)')


class Lines(html.parser.HTMLParser):
    """Flatten an HTML page into text lines; ordered-list items get their step number, and the page URL is kept."""

    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.lines, self.buffer, self.skip, self.url, self.lists = [], [], 0, '', []

    def flush(self):
        text = collector.clean(''.join(self.buffer))

        if text:
            self.lines.append(text)
        self.buffer = []

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)

        if tag in ('script', 'style', 'noscript'):
            self.skip += 1
        elif tag == 'link' and (attrs.get('rel') or '').lower() == 'canonical' and attrs.get('href'):
            self.url = self.url or attrs['href']
        elif tag == 'meta' and attrs.get('property') == 'og:url' and attrs.get('content'):
            self.url = self.url or attrs['content']
        elif tag in ('ol', 'ul'):
            self.flush()
            self.lists.append([tag, 0])
        elif tag == 'li':
            self.flush()

            if self.lists and self.lists[-1][0] == 'ol':
                self.lists[-1][1] += 1
                self.buffer.append('%d. ' % self.lists[-1][1])
        elif tag in BLOCK:
            self.flush()

    def handle_endtag(self, tag):
        if tag in ('script', 'style', 'noscript'):
            self.skip = max(0, self.skip - 1)
        elif tag in ('ol', 'ul'):
            self.flush()

            if self.lists:
                self.lists.pop()
        elif tag in BLOCK:
            self.flush()

    def handle_data(self, data):
        if not self.skip:
            self.buffer.append(data)

    def handle_comment(self, data):
        match = re.search(r'saved from url=\(\d+\)(\S+)', data)

        if match:
            self.url = self.url or match.group(1)

    def close(self):
        super().close()
        self.flush()


def html_lines(data):
    parser = Lines()
    parser.feed(data.decode('utf-8', errors='replace') if isinstance(data, bytes) else data)
    parser.close()

    return parser.url, parser.lines


def pdf_lines(path, limit):
    from pdfminer.high_level import extract_text

    text = extract_text(path, maxpages=limit or 0)

    return [collector.clean(line) for line in text.splitlines() if line.strip()]


def parse(lines, reference, skip_modules):
    """Yield records from a page's text lines (one or more logs)."""
    current, section = None, None

    def finish(log):
        if not log:
            return None

        module, level, mnemonic = log['name']
        description = join(log['description'])
        causes = join(log['causes'])
        explanation = description

        if causes:
            explanation = (description + ' ' if description else '') + 'Possible causes: ' + causes

        return {
            'identifier': '%%01%s/%s/%s' % (module, level, mnemonic),
            'component': module,
            'severity': int(level),
            'message': join(log['message']),
            'explanation': explanation,
            'recommended_action': join(log['procedure']),
            'reference': log['reference'],
        }

    for line in lines:
        match = LOG_NAME.match(line)

        if match:
            record = finish(current)

            if record:
                yield record

            module, level, mnemonic = match.group(1), match.group(2), match.group(3).strip()

            if ' ' in mnemonic or module.upper() in skip_modules:
                current = None
            else:
                current = {'name': (module, level, mnemonic), 'reference': reference, 'message': [],
                           'description': [], 'causes': [], 'procedure': [], 'seen': set()}
            section = None
            continue

        key = SECTIONS.get(line.lower().rstrip(':'))

        if key:
            # A repeated section name is a table header (such as a Parameters column), not a new section.
            if current is not None and key not in current['seen']:
                current['seen'].add(key)
                section = key
            continue

        if current is not None and section in ('message', 'description', 'causes', 'procedure'):
            current[section].append(line)

    record = finish(current)

    if record:
        yield record


def join(parts):
    return collector.clean(' '.join(parts))


def document_of(path, root):
    """The document ID of a saved file: its EDOC subdirectory, or None."""
    for part in os.path.relpath(path, root).split(os.sep):
        if re.match(r'^EDOC\d+$', part, re.I):
            return part.upper()

    return None


def page_url(nid, url):
    if url and url.startswith('http'):
        return url

    return DOC_URL % nid if nid else 'https://support.huawei.com/enterprise/en/doc/'


def main():
    args = collector.arguments(__doc__.splitlines()[0], extra)

    fetch = collector.fetcher(args, 'huawei')

    if not fetch.allowed(DOC_URL % DOCUMENTS[0][0]):
        sys.stderr.write('huawei: support.huawei.com robots.txt disallows scripts; reading saved documents only\n')

    if not args.source_dir:
        sys.stderr.write('huawei: --from DIR is required: save the Log References from support.huawei.com with a '
                         'browser (see --help and the script header):\n%s\n'
                         % '\n'.join('  %s  %s' % (DOC_URL % nid, title) for nid, title, _ in DOCUMENTS))
        return 2

    known = [nid for nid, _, _ in DOCUMENTS]
    vrp8 = {nid for nid, _, is_vrp8 in DOCUMENTS if is_vrp8}
    files = {}

    source_dir = collector.local_path(args.source_dir)

    for root, _, names in os.walk(source_dir):
        for name in sorted(names):
            path = os.path.join(root, name)
            nid = document_of(path, source_dir)
            files.setdefault(nid, []).append(path)

    order = [nid for nid in known if nid in files] + sorted(n for n in files if n and n not in known)

    if None in files:
        order.append(None)

    records, processed, used = [], 0, []

    for nid in order:
        skip = VRP8_SKIP if nid in vrp8 else set()
        before = len(records)

        for path in files[nid]:
            if args.limit and processed >= args.limit:
                break

            lower = path.lower()
            pages = []

            try:
                if lower.endswith(('.html', '.htm', '.xhtml')):
                    with open(path, 'rb') as fh:
                        pages.append(html_lines(fh.read()))
                elif lower.endswith('.zip'):
                    with zipfile.ZipFile(path) as archive:
                        for member in sorted(archive.namelist()):
                            if member.lower().endswith(('.html', '.htm', '.xhtml')):
                                url, lines = html_lines(archive.read(member))
                                pages.append((url, lines))
                elif lower.endswith('.pdf'):
                    pages.append(('', pdf_lines(path, args.limit)))
                else:
                    continue
            except (OSError, zipfile.BadZipFile, ValueError) as e:
                sys.stderr.write('huawei: cannot read %s: %s\n' % (path, e))
                continue

            processed += 1

            for url, lines in pages:
                records.extend(parse(lines, page_url(nid, url), skip))

        if len(records) > before:
            title = dict((n, t) for n, t, _ in DOCUMENTS).get(nid, nid or 'other saved pages')
            used.append('%s (%s)' % (title, DOC_URL % nid if nid else 'saved pages'))
        sys.stderr.write('huawei: %s: %d log entries\n' % (nid or 'other', len(records) - before))

    collector.write('huawei', 'Huawei', records, args.output,
                    'Huawei Log References, saved from support.huawei.com: ' + '; '.join(used))

    return 0


if __name__ == '__main__':
    sys.exit(main())
