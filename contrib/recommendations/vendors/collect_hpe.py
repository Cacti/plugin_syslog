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
"""Collect HPE Comware, AOS-CX and ArubaOS-Switch log message recommendations from the HPE Support Center.

Sources (https://support.hpe.com/hpesc/public/docDisplay?docId=<docId>), in order of precedence:

  c7-5900   c04532301        HP 5920 & 5900 Switch Series System Log Messages Reference (Comware 7, 2014)
  c7-12900  c04532292        HP FlexFabric 12900 Switch Series System Log Messages Reference (Comware 7,
                             2014); only messages that are not in the 5900 guide
  c5-5500   c04532298        HP 5500 EI & 5500 SI Switch Series System Log Messages Reference (Comware 5,
                             2014); only messages that are not in a Comware 7 guide
  aoscx     sd00007159en_us  AOS-CX Event Log Message Reference Guide (All Switch Series), current release
  aoss      a00093582en_us   Aruba Event Log Message Reference Guide for ArubaOS-Switch 16.10

The documents are read through the public HPE Support Center document API that the docDisplay viewer uses:
/hpesc/public/api/document/<docId> returns the PDF for the Comware and ArubaOS-Switch guides, and for the
multi-page AOS-CX guide /hpesc/public/api/document/<docId>/toc lists the topic pages, which are fetched one
by one. PDFs are parsed with pypdf.

Identifiers, as they appear in real syslog messages:
  Comware:  %10MODULE/LEVEL/MNEMONIC, e.g. %10IFNET/3/PHY_UPDOWN from
            "%%10IFNET/3/PHY_UPDOWN: Ethernet0/0: link status is down." (the tokenizer keeps one '%').
            MODULE is taken from the guide's example (falling back to the "<MODULE> messages" section),
            LEVEL is the documented severity level.
  AOS-CX:   the plain event ID, e.g. 4701.
  AOS-S:    the event ID zero-padded to 5 digits, e.g. 00076.

Severity: Comware uses the documented level 0-7. AOS-CX words map EMERG 0 ... DEBUG 7. AOS-S maps
Information 6, Warning 4, Debug 7 and Fatal 2 (an interpretation); "None" and "Standard" give no severity.

Precedence and filtering: documents are read in the order above and a later document only adds identifiers
(compared case-insensitively) that the earlier ones lack, so the Comware 7 form of a message wins. When a
Comware 5 message's example shows a different level than its severity row, both identifier forms are
produced. Events without a description and without a recommended action are omitted (the importer would
reject them); in practice that is most of the gaps in the ArubaOS-Switch guide. Comware 5 headings of the form
"MNEMONIC: start of message" use the part before the colon; mnemonics that still contain spaces are skipped.

Known gaps: the Comware guides are 2014 HP editions (no newer public Comware references were found); the
AOS-CX and AOS-S guides have no recommended actions; numeric AOS-CX/AOS-S IDs can collide with other numbers
in a message; HPE iLO/server messages are out of scope.

support.hpe.com is slow: use --doc to collect only some documents. If the site blocks scripted access, save
the documents with your own browser into a directory and use --from DIR: <docId>.pdf for the PDF guides
(the docDisplay viewer's download button), and for AOS-CX either <docId>.html or a directory <docId>/ with
the saved topic pages (*.html); any page containing "Event ID: <n>" tables is parsed.

Usage example:
  contrib/recommendations/vendors/collect_hpe.py -o /some/dir/hpe.json.gz
  contrib/recommendations/vendors/collect_hpe.py --doc aoscx,aoss -o /some/dir/hpe.json.gz
  contrib/recommendations/vendors/collect_hpe.py --from ~/Downloads/hpe -o /some/dir/hpe.json.gz
"""

import glob
import html
import io
import json
import os
import re
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import collector  # noqa: E402

SITE = 'https://support.hpe.com'
API = SITE + '/hpesc/public/api/document/'
VIEW = SITE + '/hpesc/public/docDisplay?docId='

# alias, docId, family, title
DOCUMENTS = [
    ('c7-5900', 'c04532301', 'comware7', 'HP 5920 & 5900 Switch Series System Log Messages Reference (Comware 7)'),
    ('c7-12900', 'c04532292', 'comware7', 'HP FlexFabric 12900 Switch Series System Log Messages Reference (Comware 7)'),
    ('c5-5500', 'c04532298', 'comware5', 'HP 5500 EI & 5500 SI Switch Series System Log Messages Reference (Comware 5)'),
    ('aoscx', 'sd00007159en_us', 'aoscx', 'AOS-CX Event Log Message Reference Guide (All Switch Series)'),
    ('aoss', 'a00093582en_us', 'aoss', 'Aruba Event Log Message Reference Guide for ArubaOS-Switch'),
]

AOSS_SEVERITY = {'information': 6, 'warning': 4, 'debug': 7, 'fatal': 2, 'none': None, 'standard': None}

MNEMONIC = re.compile(r'^[A-Za-z0-9_][A-Za-z0-9_.-]*$')


def extra(parser):
    parser.add_argument('--doc', default='',
                        help='comma-separated documents to collect, by alias or docId (default: all): '
                             + ', '.join('%s=%s' % (d[0], d[1]) for d in DOCUMENTS))
    parser.add_argument('--from', dest='from_dir', default='',
                        help='read documents saved with a browser from this directory instead of the web '
                             '(<docId>.pdf, <docId>.html or <docId>/*.html)')


def label(text):
    """Regex for a field label at the start of a line; PDF columns may wrap it anywhere."""
    return r'(?m)^[ \t]*' + r'\s*'.join(re.escape(c) for c in text.replace(' ', '')) + r'\b[ \t]*'


def tidy(text):
    """Collapse a PDF field to one line, turning bullet glyphs into dashes."""
    lines = []

    for line in (text or '').split('\n'):
        line = line.strip()
        line = re.sub(r'^[\u2022\u25cf\uf0b7{]\s*', '- ', line)
        lines.append(line)

    return collector.clean(' '.join(lines))


def pdf_pages(data):
    import pypdf

    return [page.extract_text() or '' for page in pypdf.PdfReader(io.BytesIO(data)).pages]


# ---------------------------------------------------------------- Comware

COMWARE_LABELS = [('message', 'Message text'), ('variables', 'Variable fields'), ('severity', 'Severity level'),
                  ('example', 'Example'), ('explanation', 'Explanation'), ('action', 'Recommended action')]


def parse_comware(pages, reference, family):
    """Yield Comware records from the text of a System Log Messages Reference."""
    text, page_starts = '', set()

    for page in pages:
        lines = page.split('\n')

        # Page header: blank lines and the page number.
        while lines and (not lines[0].strip() or re.fullmatch(r'\s*[ivx\d][ivx\d ]*', lines[0])):
            lines.pop(0)
        page_starts.add(len(text))
        text += '\n'.join(lines) + '\n'

    section = r'(?im)^\s*(\S+) messages\s*$'
    starts = [m.start() for m in re.finditer(label('Message text'), text)]
    sections = [(m.start(), m.group(1)) for m in re.finditer(section, text)]
    heads = []

    for start in starts:
        # The mnemonic heads the record; Comware 5 headings may add the start of the message after a colon
        # ("CFM_LOG: Command") and wrap it onto the next line.
        header, position = [], start
        lines = text[:start].rstrip().split('\n')

        for back, line in enumerate(reversed(lines[-3:])):
            if not line.strip() or re.match(r'\s*(\S+ messages|This section contains|Message text|Variable fields|'
                                            r'Severity level|Example|Explanation|Recommended)\b', line, re.I):
                break

            if re.fullmatch(r'\s*[A-Z0-9][A-Z0-9_.-]*(\s*:.*)?\s*', line):
                header = [x.strip() for x in lines[len(lines) - back - 1:]]
                break

        if not header and start in page_starts:
            # A table continued on a new page repeats its "Message text" row.
            heads.append((None, start))
            continue

        if not header and lines and lines[-1].strip():
            header = [lines[-1].strip()]

        if header:
            found = text.rfind('\n' + '\n'.join(lines[len(lines) - len(header):]), 0, start)
            position = found + 1 if found >= 0 else start

        heads.append((' '.join(header).split(':', 1)[0].strip(), position))

    entries = []

    for i, start in enumerate(starts):
        end = heads[i + 1][1] if i + 1 < len(starts) else len(text)
        end = end if end > start else starts[i + 1]
        segment = text[start:end]

        if heads[i][0] is None and entries:
            # Drop the repeated "Message text" row, then continue the previous record.
            label_end = re.match(label('Message text'), segment).end()
            repeated = re.sub(r'\s+', '', entries[-1][3])
            k, n = label_end, 0

            while k < len(segment) and n < len(repeated):
                if segment[k].isspace():
                    k += 1
                elif segment[k] == repeated[n]:
                    k += 1
                    n += 1
                else:
                    break
            entries[-1][2] += '\n' + segment[k:]
            continue

        if heads[i][0] is None:
            continue
        m = re.search(label('Message text'), segment)
        nxt = re.search(r'(?m)^\s*(Variable\s*fields|Severity\s*level)', segment)
        entries.append([heads[i][0], start, segment, segment[m.end():nxt.start() if nxt else len(segment)]])

    records = []

    for mnemonic, start, body, _ in entries:
        heading = re.search(section, body)
        body = body[:heading.start()] if heading else body
        fields, positions = {}, []

        for name, words in COMWARE_LABELS:
            m = re.search(label(words), body)

            if m:
                positions.append((m.start(), m.end(), name))
        positions.sort()

        for j, (s, e, name) in enumerate(positions):
            fields[name] = body[e:positions[j + 1][0] if j + 1 < len(positions) else len(body)]

        if not MNEMONIC.match(mnemonic):
            continue

        level = re.search(r'\d', fields.get('severity', ''))
        level = int(level.group(0)) if level else None
        example = re.sub(r'\s+', '', fields.get('example', ''))
        m = re.search(r'([A-Za-z0-9_]+)/(\d)/' + re.escape(mnemonic) + r'(?![A-Za-z0-9_])', example)
        module = m.group(1) if m else None
        example_level = int(m.group(2)) if m else None

        if module is None:
            heading = [name for pos, name in sections if pos < start]
            module = heading[-1] if heading else None

        if module is None or level is None:
            continue

        record = {
            'component': module,
            'severity': level,
            'message': re.sub(r'^[A-Za-z0-9_]+/\d/\s*' + re.escape(mnemonic) + r':\s*', '', tidy(fields.get('message'))),
            'explanation': tidy(fields.get('explanation')),
            'recommended_action': tidy(fields.get('action')),
            'reference': reference,
        }
        records.append(dict(record, identifier='%%10%s/%d/%s' % (module, level, mnemonic)))

        if family == 'comware5' and example_level is not None and example_level != level:
            records.append(dict(record, identifier='%%10%s/%d/%s' % (module, example_level, mnemonic),
                                severity=example_level))

    return records


# ---------------------------------------------------------------- ArubaOS-Switch

AOSS_LABELS = [('message', 'Message'), ('platforms', 'Platforms'), ('category', 'Category'),
               ('severity', 'Severity'), ('description', 'Description')]


def placeholders(text):
    return re.sub(r'[<{]([A-Za-z0-9_./ -]+?)[>}]', r'[\1]', text)


def parse_aoss(pages, reference):
    lines = []

    for page in pages:
        page_lines = page.split('\n')
        skip = False

        for line in page_lines:
            stripped = line.strip()

            if skip:
                skip = False
                continue

            if re.fullmatch(r'Chapter \d+', stripped) or re.match(r'\d+ Aruba Event Log Message Reference Guide', stripped):
                skip = True
                continue

            if stripped == 'Table Continued' or re.fullmatch(r'Chapter \d+ .*\d', stripped) \
                    or stripped.startswith('The following are the events related to') \
                    or re.match(r'Aruba Event Log Message Reference Guide', stripped):
                continue
            lines.append(line)

    text = '\n'.join(lines)
    heads = list(re.finditer(r'(?m)^Event ID:\s*(\d+)(?:\s*\(Severity:[^)]*\))?\s*$', text))
    records = []

    for i, head in enumerate(heads):
        body = text[head.end():heads[i + 1].start() if i + 1 < len(heads) else len(text)]
        positions = []

        for name, word in AOSS_LABELS:
            m = re.search(r'(?m)^' + word + r'\b[ \t]*', body)

            if m:
                positions.append((m.start(), m.end(), name))
        positions.sort()
        fields = {}

        for j, (s, e, name) in enumerate(positions):
            fields[name] = body[e:positions[j + 1][0] if j + 1 < len(positions) else len(body)]

        word = collector.clean(fields.get('severity')).lower()
        records.append({
            'identifier': '%05d' % int(head.group(1)),
            'component': collector.clean(fields.get('category')),
            'severity': AOSS_SEVERITY.get(word, collector.severity(word)),
            'message': placeholders(tidy(fields.get('message'))),
            'explanation': tidy(fields.get('description')),
            'recommended_action': '',
            'reference': reference,
        })

    return records


# ---------------------------------------------------------------- AOS-CX

def html_text(fragment):
    fragment = re.sub(r'(?i)<br\s*/?>|</p>|</li>', '\n', fragment)
    fragment = re.sub(r'(?i)<li[^>]*>', '- ', fragment)
    text = html.unescape(re.sub(r'<[^>]+>', ' ', fragment)).replace('\u2010', '-').replace('\u00a0', ' ')

    return collector.clean(text)


def parse_aoscx(page, reference):
    """Yield records from an AOS-CX topic page: one "Event ID: n" heading and table per event."""
    heads = list(re.finditer(r'(?is)<h\d[^>]*>\s*Event\s+ID:\s*(\d+)\s*</h\d>', page))
    records = []

    for i, head in enumerate(heads):
        body = page[head.end():heads[i + 1].start() if i + 1 < len(heads) else len(page)]
        fields = {}

        for row in re.findall(r'(?is)<tr[^>]*>(.*?)</tr>', body):
            cells = re.findall(r'(?is)<t[dh][^>]*>(.*?)</t[dh]>', row)

            if len(cells) >= 2:
                fields[html_text(cells[0]).lower()] = html_text(cells[1])

        records.append({
            'identifier': head.group(1),
            'component': fields.get('category', ''),
            'severity': collector.severity(fields.get('severity', '').replace('LOG_', '')),
            'message': placeholders(fields.get('message', '')),
            'explanation': fields.get('description', ''),
            'recommended_action': '',
            'reference': reference,
        })

    return records


def toc_pages(toc):
    """Topic links below the "Event Categories" node (or all topics if there is none), in order."""
    def walk(nodes):
        for node in nodes or []:
            yield node
            yield from walk(node.get('children'))

    nodes = list(walk(toc))
    roots = [n for n in nodes if 'event categories' in (n.get('topicName') or '').lower()]
    chosen = list(walk(roots[0].get('children'))) if roots else nodes

    return [n['topicLink'] for n in chosen if n.get('topicLink')]


# ---------------------------------------------------------------- driver

def select(spec):
    if not spec:
        return list(DOCUMENTS)

    wanted = {s.strip().lower() for s in spec.split(',') if s.strip()}
    known = {d[0] for d in DOCUMENTS} | {d[1].lower() for d in DOCUMENTS}
    unknown = wanted - known

    if unknown:
        raise SystemExit('unknown --doc %s; choose from %s' % (', '.join(sorted(unknown)),
                                                              ', '.join(d[0] for d in DOCUMENTS)))

    return [d for d in DOCUMENTS if d[0] in wanted or d[1].lower() in wanted]


def from_dir(directory, docid, family):
    """Records from files saved with a browser, or None when none are present."""
    reference = VIEW + docid
    directory = collector.local_path(directory)
    pdf = os.path.join(directory, docid + '.pdf')

    if family != 'aoscx' and os.path.exists(pdf):
        with open(pdf, 'rb') as fh:
            pages = pdf_pages(fh.read())

        return parse_aoss(pages, reference) if family == 'aoss' else parse_comware(pages, reference, family)

    if family == 'aoscx':
        files = sorted(glob.glob(os.path.join(directory, docid + '.htm*'))
                       + glob.glob(os.path.join(directory, docid, '*.htm*')))
        records = []

        for name in files:
            with open(name, encoding='utf-8', errors='replace') as fh:
                page = fh.read()
            guid = re.search(r'page=(GUID-[0-9A-Fa-f-]+\.html)', page)
            ref = reference + ('&page=%s&docLocale=en_US' % guid.group(1) if guid and len(files) > 1 else '')
            records.extend(parse_aoscx(page, ref))

        return records if files else None

    return None


def collect(args, fetch, docid, family, budget):
    """Records for one document from the web; budget is the number of pages still allowed (0 = no limit)."""
    reference = VIEW + docid

    if family == 'aoscx':
        toc = json.loads(fetch.get(API + docid + '/toc'))
        links = toc_pages(toc)
        records, used = [], 0

        for link in links:
            if budget and used >= budget:
                break
            page = fetch.get(link)
            used += 1

            if page.lstrip().startswith('{'):
                page = json.loads(page).get('page_html') or ''
            guid = re.search(r'page=([^&]+)', link)
            ref = reference + ('&page=%s&docLocale=en_US' % guid.group(1) if guid else '')
            records.extend(parse_aoscx(page, ref))

        return records, used

    data = fetch.get(API + docid, binary=True)

    if not data.startswith(b'%PDF'):
        raise IOError('%s did not return a PDF; save it with a browser and use --from' % docid)

    pages = pdf_pages(data)

    if family == 'aoss':
        return parse_aoss(pages, reference), 1

    return parse_comware(pages, reference, family), 1


def main():
    args = collector.arguments(__doc__.splitlines()[0], extra)
    fetch = None if args.from_dir else collector.fetcher(args, 'hpe')
    documents = select(args.doc)
    records, seen, used, docids = [], set(), 0, []

    for alias, docid, family, title in documents:
        if args.limit and used >= args.limit:
            break

        if args.from_dir:
            found = from_dir(args.from_dir, docid, family)

            if found is None:
                sys.stderr.write('hpe: %s (%s) not found in %s, skipped\n' % (alias, docid, args.from_dir))
                continue
            count = 1
        else:
            try:
                found, count = collect(args, fetch, docid, family, args.limit - used if args.limit else 0)
            except (IOError, PermissionError) as e:
                sys.stderr.write('hpe: %s (%s): %s\n' % (alias, docid, e))
                continue

        used += count
        docids.append(docid)
        kept = missing = earlier = 0

        for record in found:
            # Earlier documents take precedence: a later guide only adds identifiers they lack.
            if record['identifier'].lower() in seen:
                earlier += 1
                continue

            if not (record['explanation'] or record['recommended_action']):
                missing += 1
                continue
            seen.add(record['identifier'].lower())
            records.append(record)
            kept += 1

        sys.stderr.write('hpe: %s (%s): %d records, %d without description omitted, %d already in an earlier guide\n'
                         % (alias, docid, kept, missing, earlier))

    source = 'HPE Comware, AOS-CX and ArubaOS-Switch log message references, HPE Support Center (%s)' % \
             ', '.join(VIEW + d for d in docids)
    collector.write('hpe', 'HPE', records, args.output, source)

    return 0


if __name__ == '__main__':
    sys.exit(main())
