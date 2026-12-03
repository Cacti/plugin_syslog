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
"""Convert Wazuh ruleset rules into syslog-recommendations pattern records.

Reads the rule and decoder XML of a Wazuh release (ruleset/rules and
ruleset/decoders, GPL-2.0) and writes, on standard output, a
syslog-recommendations document whose records are pattern records: the
rule's own <match>/<regex> conditions and those it inherits through if_sid
and decoded_as become one PCRE pattern, and the program named by the rule
or its decoder becomes the record's program. The output is the input of
build_catalogues.py linux-wazuh.

Only rules that can be evaluated on a syslog message alone are converted.
Skipped: level 0 rules, correlation rules (frequency, if_matched_*, same_*,
different_*), rules that test fields a Wazuh decoder extracted (srcip, user,
field, ...), rules that inherit through if_group or if_level, rules without a
message condition, and the generic rules listed in EXCLUDE. Records are
ordered program-bound first, then by severity, because the plugin tries
pattern records in import order.

Usage: extract_wazuh_rules.py TAG RULESET_DIR > linux-wazuh.json
       RULESET_DIR is the release's ruleset directory (with rules/ and decoders/).
"""

import collections
import json
import os
import re
import sys
import xml.etree.ElementTree as ET

# The rule files converted, by group.
GROUPS = {
    'Core Linux': ['0020-syslog_rules.xml', '0085-pam_rules.xml', '0095-sshd_rules.xml', '0285-systemd_rules.xml',
                   '0290-firewalld_rules.xml', '0305-dropbear_rules.xml', '0315-apparmor_rules.xml',
                   '0365-auditd_rules.xml', '0375-usb_rules.xml', '0455-docker_rules.xml'],
    'Mail': ['0025-sendmail_rules.xml', '0030-postfix_rules.xml', '0035-spamd_rules.xml', '0040-imapd_rules.xml',
             '0045-mailscanner_rules.xml', '0055-courier_rules.xml', '0155-dovecot_rules.xml',
             '0160-vmpop3d_rules.xml', '0165-vpopmail_rules.xml', '0325-opensmtpd_rules.xml', '0515-exim_rules.xml'],
    'Network services': ['0090-telnetd_rules.xml', '0115-arpwatch_rules.xml', '0170-ftpd_rules.xml',
                         '0175-proftpd_rules.xml', '0180-pure-ftpd_rules.xml', '0185-vsftpd_rules.xml',
                         '0195-named_rules.xml', '0200-smbd_rules.xml', '0205-racoon_rules.xml',
                         '0250-apache_rules.xml', '0260-nginx_rules.xml', '0275-squid_rules.xml',
                         '0335-unbound_rules.xml', '0400-openvpn_rules.xml'],
    'Databases and applications': ['0295-mysql_rules.xml', '0300-postgresql_rules.xml', '0320-clam_av_rules.xml',
                                   '0340-puppet_rules.xml', '0380-redis_rules.xml', '0420-freeipa_rules.xml',
                                   '0450-mongodb_rules.xml', '0535-mariadb_rules.xml'],
}

# Conditions on values a Wazuh decoder extracted, or on other events; a
# syslog message alone cannot be checked against them.
UNSUPPORTED = {
    'if_group', 'if_level', 'if_matched_sid', 'if_matched_group', 'if_fts', 'same_source_ip', 'same_srcip',
    'same_user', 'same_id', 'same_location', 'same_srcport', 'same_dstport', 'same_protocol', 'same_action',
    'same_dstip', 'same_url', 'same_field', 'different_srcip', 'different_url', 'different_srcgeoip',
    'different_field', 'notsame_source_ip', 'notsame_user', 'notsame_id', 'notsame_field', 'srcip', 'dstip',
    'srcport', 'dstport', 'user', 'srcuser', 'dstuser', 'url', 'id', 'action', 'status', 'protocol',
    'system_name', 'extra_data', 'hostname', 'data', 'location', 'field', 'list', 'srcgeoip', 'dstgeoip',
    'time', 'weekday', 'category', 'check_diff', 'mitre_technique', 'global_frequency',
}

OSREGEX_CLASS = {
    'w': '[A-Za-z0-9@_-]', 'W': '[^A-Za-z0-9@_-]', 'd': '[0-9]', 'D': '[^0-9]', 's': ' ', 'S': '[^ ]',
    't': '\\t', 'p': '[()*+,.:;<=>?\\[\\]!"\'#$%&|{}-]', '.': '.',
}

SEVERITY_BY_LEVEL = [(12, 2), (10, 3), (7, 4), (4, 5), (1, 6)]

# The longest pattern the plugin imports.
MAX_PATTERN_LENGTH = 1024

# Rules too generic to explain anything; they would match most error messages.
EXCLUDE = {
    '1002': 'matches any message containing a common word such as error, failed or denied',
}


def read_xml(base, name):
    # Only read files directly inside the ruleset directory being converted.
    base = os.path.realpath(base)
    path = os.path.realpath(os.path.join(base, os.path.basename(name)))

    if os.path.dirname(path) != base or not path.endswith('.xml'):
        raise ValueError('refusing to read %r outside %r' % (name, base))

    with open(path, encoding='utf-8', errors='replace') as fh:
        text = fh.read()

    # The files hold several top-level elements; wrap them so they parse.
    body = re.sub(r'<\?xml[^>]*\?>', '', text)
    body = re.sub(r'<!--.*?-->', '', body, flags=re.S)
    body = re.sub(r'&(?!(amp|lt|gt|quot|apos|#\d+|#x[0-9a-fA-F]+);)', '&amp;', body)
    body = re.sub(r'<(?![A-Za-z/!?])', '&lt;', body)

    return text, ET.fromstring('<root>' + body + '</root>')


def pcre_literal(text):
    return re.sub(r'([\\^$.|?*+()\[\]{}/#\s-])', lambda m: '\\' + m.group(1) if m.group(1) != ' ' else ' ', text)


def split_alternatives(text):
    """Split on | that is not escaped with a backslash."""
    out, current, i = [], '', 0

    while i < len(text):
        if text[i] == '\\' and i + 1 < len(text):
            current += text[i:i + 2]
            i += 2
            continue

        if text[i] == '|':
            out.append(current)
            current = ''
        else:
            current += text[i]
        i += 1

    out.append(current)

    return out


def osmatch_to_pcre(text):
    alternatives = []

    for alt in text.split('|'):
        start = alt.startswith('^')
        end = alt.endswith('$') and len(alt) > (1 if start else 0)
        core = alt[1 if start else 0:len(alt) - (1 if end else 0)]
        alternatives.append(('^' if start else '') + pcre_literal(core) + ('$' if end else ''))

    return '(?i)(?:' + '|'.join(alternatives) + ')'


def osregex_to_pcre(text):
    alternatives = []

    for alt in split_alternatives(text):
        out, i = '', 0

        if alt.startswith('^'):
            out, i = '^', 1

        while i < len(alt):
            c = alt[i]

            if c == '\\' and i + 1 < len(alt):
                n = alt[i + 1]
                i += 2

                if n in OSREGEX_CLASS:
                    out += OSREGEX_CLASS[n]

                    if i < len(alt) and alt[i] in '+*':
                        out += alt[i]
                        i += 1
                else:
                    out += pcre_literal(n)
                continue

            if c == '$' and i == len(alt) - 1:
                out += '$'
            elif c in '()':
                out += '(?:' if c == '(' else ')'
            else:
                out += pcre_literal(c)
            i += 1

        alternatives.append(out)

    return '(?i)(?:' + '|'.join(alternatives) + ')'


def expression(text, kind):
    if kind == 'pcre2':
        return '(?:' + text + ')'

    return osregex_to_pcre(text) if kind == 'osregex' else osmatch_to_pcre(text)


def program_names(text):
    """The program globs an osmatch program_name accepts, or None when it is not a plain list.

    ^name$ is exact, ^name a prefix (name*), name$ a suffix (*name) and a bare
    name matches anywhere (*name*), as OS_Match does.
    """
    names = []

    for alt in text.split('|'):
        alt = alt.strip()
        start, end = alt.startswith('^'), alt.endswith('$')
        name = alt[1 if start else 0:len(alt) - (1 if end else 0)]

        if not re.fullmatch(r'[A-Za-z0-9_.@/-]+', name):
            return None
        names.append(('' if start else '*') + name + ('' if end else '*'))

    return names


def collect_condition(element, tag, default_kind):
    """A rule's or decoder's condition of one tag: concatenated text and the last label's attributes."""
    labels = element.findall(tag)

    if not labels:
        return None

    text = ''.join((label.text or '') for label in labels)
    kind = labels[-1].get('type', default_kind)
    negate = labels[-1].get('negate', 'no') == 'yes'

    if kind == 'osmatch' and text.startswith('!'):
        text, negate = text[1:], not negate

    return {'text': text, 'kind': kind, 'negate': negate}


class Ruleset:
    def __init__(self, root):
        self.root = root
        self.rules = {}
        self.vars = {}
        self.decoders = collections.defaultdict(list)
        self.children = collections.defaultdict(list)
        self.text = {}

        for name in sorted(os.listdir(os.path.join(root, 'rules'))):
            if not name.endswith('.xml'):
                continue
            text, tree = read_xml(os.path.join(root, 'rules'), name)
            self.text[name] = text

            for var in tree.iter('var'):
                self.vars[var.get('name')] = (var.text or '').strip()

            for rule in tree.iter('rule'):
                self.rules[rule.get('id')] = (name, rule)

        for name in sorted(os.listdir(os.path.join(root, 'decoders'))):
            if not name.endswith('.xml'):
                continue
            _, tree = read_xml(os.path.join(root, 'decoders'), name)

            for decoder in tree.iter('decoder'):
                if decoder.find('parent') is None:
                    self.decoders[decoder.get('name')].append(decoder)
                else:
                    self.children[decoder.get('name')].append(decoder)

    def expand(self, text):
        for name in sorted(self.vars, key=len, reverse=True):
            text = re.sub(r'(?<!\\)\$' + re.escape(name) + r'\b', lambda m: self.vars[name], text)

        return text

    def decoder_variants(self, name):
        """Each decoder with that name as (programs or None, conditions).

        A child decoder (a rule can name one that uses its own name) adds its
        prematch to its parent's program and conditions.
        """
        if name not in self.decoders and name in self.children:
            variants = []

            for child in self.children[name]:
                parents = self.decoder_variants((child.findtext('parent') or '').strip())

                if parents is None:
                    return None

                prematch = collect_condition(child, 'prematch', 'osregex')

                for programs, conditions in parents:
                    extra = []

                    if prematch:
                        extra = [dict(prematch)]

                        # Matched after the parent's prematch, so ^ no longer means the message start.
                        if conditions and (child.find('prematch').get('offset') or '') == 'after_parent':
                            extra[0]['text'] = extra[0]['text'].lstrip('^')
                    variants.append((programs, conditions + extra))

            return variants or None

        variants = []

        for decoder in self.decoders.get(name, []):
            conditions = []
            programs = None
            program = decoder.find('program_name')

            if program is not None and (program.text or '').strip():
                programs = program_names(program.text.strip())

                if programs is None:
                    return None

            prematch = collect_condition(decoder, 'prematch', 'osregex')

            if prematch:
                conditions.append(prematch)

            variants.append((programs, conditions))

        return variants or None

    def variants(self, rule_id, seen=()):
        """Every (program, conditions) combination under which the rule can fire, or None when it cannot be converted."""
        if rule_id not in self.rules or rule_id in seen:
            return None

        _, rule = self.rules[rule_id]

        if rule.get('frequency') or rule.get('timeframe') or rule.get('maxsize') or {child.tag for child in rule} & UNSUPPORTED:
            return None

        own = [c for c in (collect_condition(rule, 'match', 'osmatch'), collect_condition(rule, 'regex', 'osregex')) if c]
        program = rule.find('program_name')
        own_programs = None

        if program is not None and (program.text or '').strip():
            own_programs = program_names(program.text.strip())

            if own_programs is None:
                return None

        bases = [(None, [])]
        decoded = rule.findtext('decoded_as')

        if decoded:
            decoder = self.decoder_variants(decoded.strip())

            if decoder is None:
                return None
            bases = [(programs, conditions) for programs, conditions in decoder]

        parents = re.split(r'[,\s]+', (rule.findtext('if_sid') or '').strip())
        parents = [p for p in parents if p]

        if parents:
            inherited = []

            for parent in parents:
                found = self.variants(parent, seen + (rule_id,))

                if found is None:
                    return None
                inherited.extend(found)

            bases = [(p2 if p1 is None else p1 if p2 is None else ([x for x in p1 if x in p2] or p2), c1 + c2)
                     for p1, c1 in bases for p2, c2 in inherited]

        out = []

        for programs, conditions in bases:
            # A rule's own program_name is the narrower constraint.
            if own_programs is not None:
                programs = own_programs
            out.append((programs, conditions + own))

        return out


def combine(ruleset, conditions):
    parts = []

    for condition in conditions:
        pattern = expression(ruleset.expand(condition['text']), condition['kind'])
        parts.append((pattern, condition['negate']))

    if len(parts) == 1 and not parts[0][1]:
        return parts[0][0]

    out = '^'

    for pattern, negate in parts:
        # Each condition is tested from the start of the message, so
        # conditions anchored with ^ keep their meaning.
        out += ('(?!' if negate else '(?=') + '.*?' + pattern + ')'

    return out


def severity(level):
    for minimum, value in SEVERITY_BY_LEVEL:
        if level >= minimum:
            return value

    return None


def line_of(text, rule_id):
    index = text.find('<rule id="%s"' % rule_id)

    return text.count('\n', 0, index) + 1 if index >= 0 else None


def explanation(rule, rule_id, level, group):
    # Wazuh concatenates a rule's <description> elements into one description.
    description = ''.join(d.text or '' for d in rule.findall('description')).strip()
    description = re.sub(r'\$\((\w+)\)', r'[\1]', description)
    parts = [description if description.endswith('.') else description + '.']
    info = [i.text.strip() for i in rule.findall('info') if (i.get('type') or 'text') == 'text' and (i.text or '').strip()]

    if info:
        parts.append(' '.join(info))

    groups = [g for g in re.split(r'[,\s]+', ','.join((g.text or '') for g in rule.findall('group'))) if g and not re.match(
        r'(pci_dss|gdpr|hipaa|nist_800_53|tsc|gpg13)_', g)]
    mitre = [m.text.strip() for m in rule.iter('id') if m.text and re.match(r'T\d{4}', m.text.strip())]
    detail = 'Wazuh rule %s (%s, level %d)' % (rule_id, group, level)

    if groups:
        detail += ', groups: ' + ', '.join(groups)

    if mitre:
        detail += ', MITRE ATT&CK: ' + ', '.join(mitre)
    parts.append(detail + '.')

    return description, ' '.join(parts)


def main(argv):
    if len(argv) != 3:
        sys.stderr.write(__doc__)
        return 2

    tag, root = argv[1], argv[2]
    ruleset = Ruleset(root)
    records, skipped = [], collections.Counter()

    for group, files in GROUPS.items():
        for name in files:
            if name not in ruleset.text:
                skipped['missing file ' + name] += 1
                continue

            for rule_id, (rule_file, rule) in ruleset.rules.items():
                if rule_file != name:
                    continue

                level = int(rule.get('level', '0'))

                if level == 0:
                    skipped['level 0'] += 1
                    continue

                if rule_id in EXCLUDE:
                    skipped['excluded as too generic'] += 1
                    continue

                variants = ruleset.variants(rule_id)

                if variants is None:
                    skipped['correlation or decoded fields'] += 1
                    continue

                variants = [(p, c) for p, c in variants if c]

                # A program-bound variant whose conditions include all of an
                # any-program variant's matches nothing that one does not.
                variants = [(p, c) for p, c in variants if p is None or not any(
                    q is None and all(x in c for x in d) for q, d in variants)]

                if not variants:
                    skipped['no message condition'] += 1
                    continue

                message, text = explanation(rule, rule_id, level, group)
                links = [i.text.strip() for i in rule.findall('info') if i.get('type') == 'link' and (i.text or '').strip()]
                line = line_of(ruleset.text[name], rule_id)
                reference = 'https://github.com/wazuh/wazuh/blob/%s/ruleset/rules/%s%s' % (tag, name, '#L%d' % line if line else '')
                component = re.sub(r'(?:^\d+-)|(?:_rules\.xml$)', '', name)
                by_program = {}

                for programs, conditions in variants:
                    for program in programs or ['']:
                        patterns = by_program.setdefault(program, [])
                        pattern = combine(ruleset, conditions)

                        if pattern not in patterns:
                            patterns.append(pattern)

                # One record per program: alternatives of the same rule become
                # one OR pattern, so a message cannot match the rule twice. A
                # join longer than the plugin accepts stays split; the plugin
                # still lists the rule once, as the records share their text.
                expanded = []

                for program, patterns in by_program.items():
                    joined = '|'.join('(?:%s)' % p for p in patterns)

                    if len(patterns) > 1 and len(joined) <= MAX_PATTERN_LENGTH:
                        patterns = [joined]
                    expanded.extend((program, p) for p in patterns)

                for index, (program, pattern) in enumerate(expanded):
                    records.append({
                        'vendor': 'Linux',
                        'identifier': 'wazuh-%s%s' % (rule_id, '' if index == 0 else '-%d' % (index + 1)),
                        'component': program.strip('*') or component,
                        'severity': severity(level),
                        'message': message,
                        'explanation': text,
                        'recommended_action': '',
                        'reference': '\n'.join([reference] + links),
                        'regex': pattern,
                        'program': program,
                    })

    for reason, count in sorted(skipped.items()):
        sys.stderr.write('skipped %d: %s\n' % (count, reason))
    sys.stderr.write('records %d\n' % len(records))

    # Pattern records are tried in import order: rules bound to a program
    # first, then the more severe, so specific advice wins over generic.
    records.sort(key=lambda r: (r['program'] == '', 7 if r['severity'] is None else r['severity'],
                                int(re.match(r'wazuh-(\d+)', r['identifier']).group(1)), r['identifier']))

    json.dump({'format': 'syslog-recommendations', 'version': 1, 'recommendations': records}, sys.stdout,
              indent=2, ensure_ascii=False)
    sys.stdout.write('\n')

    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
