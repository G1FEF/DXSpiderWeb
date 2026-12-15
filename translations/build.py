from html import escape
import json
import re
from pathlib import Path
from xml.etree import ElementTree as ET

translations_dir = Path(__file__).resolve().parent
out = translations_dir.parent / 'public'
source = (translations_dir / 'english-base.html').read_text()
base_url = 'https://www.dxspider.net/'
# Keep the picker in English alphabetical order while displaying native names.
languages = {
    'bn': ('বাংলা', 'bd', 'bn.html'),
    'en': ('English', 'gb', './'),
    'fi': ('Suomi', 'fi', 'fi.html'),
    'fr': ('Français', 'fr', 'fr.html'),
    'hi': ('हिन्दी', 'in', 'hi.html'),
    'it': ('Italiano', 'it', 'it.html'),
    'ja': ('日本語', 'jp', 'ja.html'),
    'zh-Hans': ('简体中文', 'cn', 'zh-hans.html'),  # Mandarin Chinese
    'pt': ('Português', 'br', 'pt.html'),
    'pa': ('ਪੰਜਾਬੀ', 'in', 'pa.html'),
    'ru': ('Русский', 'ru', 'ru.html'),
    'es': ('Español', 'es', 'es.html'),
    'de': ('Deutsch', 'de', 'de.html'),  # Standard German
    'sv': ('Svenska', 'se', 'sv.html'),
    'tr': ('Türkçe', 'tr', 'tr.html'),
    'uk': ('Українська', 'ua', 'uk.html'),
}
phrases = [
    'Amateur Radio DX Cluster Software',
    'DXSpider is open-source DX cluster software for amateur radio. Connect to a node for live DX spots, or find Mojo downloads, Linux setup and upgrade guides.',
    'Skip to content', 'Main', 'Release', 'Operators', 'Sysops', 'Support',
    'Amateur radio DX cluster software',
    'DXSpider is open-source software that links amateur radio nodes to share DX spots in real time. A spot tells you which callsign was heard and on what frequency, so you can tune in. Connect to an existing cluster or run a node of your own.',
    'Download DXSpider', 'Connect to a node', 'DXSpider console', 'Build 940 example', 'your callsign',
    'Build 940 highlights',
    'Mojo is the recommended branch for new installations. This build 940 snapshot covers DXWeb, DXWeb Admin and changes to session handling, user database recovery and spot filtering lists.',
    'DXWeb and DXWeb Admin',
    'DXWeb is a browser client for operators. DXWeb Admin gives sysops a separate interface for monitoring peers, reviewing metrics and managing registrations. Each application is configured separately.',
    'DXWeb installation guide', 'Database and list recovery',
    'Mojo can rebuild a missing SQLite user database from its weekly export. At startup it can also repair malformed filtering lists, preserving recoverable entries and backing up originals.',
    'Build 940 changelog', 'Duplicate sessions',
    'Build 940 limits session takeover to the local console and DXWeb Admin. Sysops can enable duplicate-login rejection logging through the <code>duplogin</code> debug category.',
    'Build 940 commit', 'Run <code>show/version</code> on your node to see its installed build.',
    'Getting started', 'Connect to a DX cluster',
    "Use a Telnet client or enter the host and port below in your logging software’s DX cluster settings. Try G1FEF's node and enter your callsign when prompted. Check with the node’s sysop about registration before posting spots.",
    'Once connected, try <code>show/dx on 20m</code> to see recent spots on the 20-metre band. Use spot filters to choose what appears in your live feed.',
    'How to connect to a DXSpider node', 'DXSpider user manual', 'DX spot filtering guide', 'DXSpider user commands',
    'Run a DXSpider node',
    'Install DXSpider Mojo on Linux from Git and use the configuration guide to set up your node. If you run v1.55, back up your installation before upgrading. Sysops can also connect an optional Reverse Beacon Network (RBN) feed for automatically generated spots.',
    'Download DXSpider Mojo from GitHub', 'EA3CV mirror', 'DXSpider installation manual',
    'Upgrade from DXSpider v1.55 to Mojo', 'Configuration and RBN setup',
    'DXSpider documentation and support',
    'The DXSpider wiki has command references, node configuration and troubleshooting guides. The support mailing list is where operators and sysops can ask questions about installation, upgrades and running a node.',
    'DXSpider wiki', 'DXSpider support mailing list', 'DXSpider was created by Dirk Koopman, G1TLH, in 1998.', 'Artistic License 2.0',
    'Network activity',
    'Open-source DX cluster software for amateur radio.',
]

language_label = {
    'en': 'Language', 'zh-Hans': '语言', 'es': 'Idioma', 'hi': 'भाषा',
    'pt': 'Idioma', 'bn': 'ভাষা', 'pa': 'ਭਾਸ਼ਾ', 'ru': 'Язык',
    'ja': '言語', 'tr': 'Dil', 'fr': 'Langue', 'de': 'Sprache',
    'fi': 'Kieli', 'it': 'Lingua', 'sv': 'Språk', 'uk': 'Мова',
}

def url(code):
    return base_url + ('' if code == 'en' else page_file('home', code))

page_keys = """
skip main home activity lead loading javascript coverage history history_note nodes explainer search placeholder
status_filter all visible missing_route not_seen endpoint_unreachable page_size caption node status seen_by
missing_from reported_users first_seen last_seen pagination previous next stale captured
partial overview observer_count observer_down never history_sample page results no_results
unknown unavailable cookies cookie_heading cookie_body choices choice_body privacy
privacy_info privacy_info_body privacy_network privacy_network_body rights rights_body terms terms_use
terms_use_body terms_content terms_content_body terms_rights terms_rights_body software_version
software_chart software_lead software_type software_nodes software_share software_other software_total software_empty
spots_title spots_lead spots_count spots_dx spots_frequency spots_time spots_spotter spots_comment spots_from
spots_empty spots_stale spots_unavailable
map_title map_note map_focus map_links map_empty
observer_title observer_description observer_intro observer_account_heading observer_account
observer_account_note observer_install_heading observer_download observer_install_note
observer_allow_heading observer_allow_file observer_allow_console
observer_test_heading observer_test_note observer_contact_heading observer_contact
website_repo_label
published_snapshot
builds_title build_number build_unknown builds_empty
privacy_logs privacy_logs_body contact_cookie
about about_intro about_maintainers about_translations about_contributions
contact_heading contact_english contact_name contact_email contact_subject contact_message
contact_captcha contact_send contact_requires_js contact_sent contact_invalid contact_verify contact_unavailable
about_hosting
node_not_found version software_source source_verified source_configured source_peer source_observer
source_reference source_compatibility users_timestamp direct_check reachable observer peer link_type
link_uptime link_rtt observer_state responding not_responding last_poll
""".split()

dynamic_keys = """
visible missing_route not_seen endpoint_unreachable stale captured partial overview observer_count observer_down
never history_sample page results no_results unknown unavailable
""".split()

policy_sections = {
    'cookies': [('cookie_heading', 'cookie_body'), ('choices', 'choice_body')],
    'privacy': [('privacy_info', 'privacy_info_body'), ('privacy_logs', 'privacy_logs_body'),
                ('privacy_network', 'privacy_network_body'), ('rights', 'rights_body')],
    'terms': [('terms_use', 'terms_use_body'), ('terms_content', 'terms_content_body'), ('terms_rights', 'terms_rights_body')],
}

def page_file(kind, code):
    if kind == 'home':
        return languages[code][2]
    stem = {'cookies': 'cookies', 'privacy': 'privacy', 'terms': 'terms-of-use',
            'software': 'network-software', 'spots': 'live-spots',
            'observer': 'observer-collaboration', 'about': 'about', 'node': 'network-node'}.get(kind, 'network-activity')
    return stem + ('' if code == 'en' else '-' + code.lower()) + '.html'

def alternate_links(kind):
    result = [f'<link rel="alternate" hreflang="{code}" href="{base_url}{page_file(kind, code)}">' for code in languages]
    result.append(f'<link rel="alternate" hreflang="x-default" href="{base_url}{page_file(kind, "en")}">')
    return '\n'.join(result)

def language_menu(code, kind):
    name, flag, _ = languages[code]
    summary = f'<span class="visually-hidden">{language_label[code]}: </span><img src="flags/{flag}.png" alt="" width="20" height="14"> <span lang="{code}" dir="auto">{name}</span>'
    choices = []
    for other, (other_name, other_flag, _) in languages.items():
        href = page_file(kind, other)
        active = ' aria-current="page"' if other == code else ''
        choices.append(f'          <li><a href="{href}" data-language-page hreflang="{other}" lang="{other}"{active}><img src="flags/{other_flag}.png" alt="" width="20" height="14"> <bdi>{other_name}</bdi></a></li>')
    return '\n'.join([
        '      <details class="language-picker">', f'        <summary>{summary}</summary>',
        '        <ul>', *choices, '        </ul>', '      </details>',
    ])

home_sections = ('Release', 'Operators', 'Sysops', 'Support')
credit = 'DXSpider was created by Dirk Koopman, G1TLH, in 1998.'
license_label = 'Artistic License 2.0'
header_phrases = {'Main', 'Network activity', credit, license_label, *home_sections}

def site_header(code, kind, text, home_text):
    home = page_file('home', code)
    destinations = [
        ('home', home, text['home']),
        *((None, f'{home}#{label.lower()}', home_text[label]) for label in home_sections),
        ('activity', page_file('activity', code), text['activity']),
        ('software', page_file('software', code), text['software_chart']),
        ('spots', page_file('spots', code), text['spots_title']),
    ]
    links = []
    for target, href, label in destinations:
        current = ' aria-current="page"' if target == kind else ''
        links.append(f'      <a href="{href}"{current}>{escape(label)}</a>')
    return '\n'.join([
        '<header class="site-header">',
        '  <div class="wrap header-row">',
        f'    <a class="brand" href="{home}"><span class="mark" aria-hidden="true"></span>DXSpider</a>',
        f'    <nav aria-label="{escape(text["main"])}">', *links, '    </nav>',
        language_menu(code, kind),
        '  </div>',
        '</header>',
    ])

def site_footer(code, kind, text, home_text):
    links = []
    for page in ('about', *policy_sections):
        current = ' aria-current="page"' if kind == page else ''
        links.append(f'<a href="{page_file(page, code)}"{current}>{escape(text[page])}</a>')
    home_top = page_file('home', code) + '#top'
    footer = [
        '  <div class="wrap footer-row">',
        f'    <a class="brand footer-brand" href="{home_top}"><span class="mark" aria-hidden="true"></span>DXSpider</a>',
        f'    <nav class="footer-links" aria-label="{escape(text["main"])}">{" ".join(links)}</nav>',
    ]
    if kind == 'home':
        license_url = 'https://github.com/EA3CV/dxspider/blob/83bb14958536748a81ba22bb205536ab761250d1/LICENSE'
        footer.extend([
            f'    <p>{escape(home_text[credit])}</p>',
            f'    <a href="{license_url}" target="_blank" rel="noopener">{escape(home_text[license_label])}</a>',
        ])
    return '\n'.join([*footer, '  </div>'])


activity_template = (translations_dir / 'network-activity-base.html').read_text()
node_template = (translations_dir / 'network-node-base.html').read_text()
software_template = (translations_dir / 'network-software-base.html').read_text()
spots_template = (translations_dir / 'live-spots-base.html').read_text()
policy_template = (translations_dir / 'policy-base.html').read_text()
about_template = (translations_dir / 'about-base.html').read_text()
observer_template = (translations_dir / 'observer-collaboration-base.html').read_text()
website_repo = 'https://github.com/G1FEF/DXSpiderWeb'
webnodes_download = 'https://raw.githubusercontent.com/G1FEF/DXSpiderWeb/main/dxspider/local_cmd/show/webnodes.pl'
additional_pages = ('activity', 'node', 'software', 'spots', 'observer', 'about', *policy_sections)

def render_additional_page(kind, code, direction, text, home_text):
    values = {key: escape(value) for key, value in text.items()}
    values.update(
        lang=code, direction=direction, canonical=base_url + page_file(kind, code),
        alternates=alternate_links(kind),
        contact_url=page_file('about', code) + '#contact-heading',
        header=site_header(code, kind, text, home_text),
        footer=site_footer(code, kind, text, home_text),
    )
    if kind == 'activity':
        keys = (*dynamic_keys, 'published_snapshot')
        values['observer_url'] = page_file('observer', code)
        values['node_details_url'] = page_file('node', code)
        template = activity_template
    elif kind == 'node':
        keys = ('captured', 'stale', 'unavailable', 'node_not_found', 'node', 'visible', 'missing_route',
                'not_seen', 'endpoint_unreachable', 'unknown', 'reachable', 'source_verified',
                'source_configured', 'source_peer', 'source_observer', 'source_reference',
                'source_compatibility', 'responding', 'not_responding')
        values['activity_url'] = page_file('activity', code)
        template = node_template
    elif kind == 'observer':
        values['webnodes_download'] = webnodes_download
        template = observer_template
    elif kind == 'about':
        hosting_link = '<a href="https://www.hamserve.uk" target="_blank" rel="noopener">HamServe</a>'
        values['about_hosting'] = values['about_hosting'].replace('{host}', hosting_link)
        keys = ('contact_sent', 'contact_invalid', 'contact_verify', 'contact_unavailable')
        template = about_template
    elif kind in ('software', 'spots'):
        if kind == 'software':
            keys = ('captured', 'stale', 'partial', 'unavailable', 'software_other', 'software_empty',
                    'software_total', 'published_snapshot', 'build_unknown', 'builds_empty')
            template = software_template
        else:
            keys = ('spots_from', 'spots_empty', 'spots_stale', 'spots_unavailable')
            template = spots_template
    else:
        sections = policy_sections[kind]
        if kind == 'cookies':
            values['cookie_body'] += ' ' + values['contact_cookie']
        values['title'] = values[kind]
        values['description'] = values[sections[0][1]]
        values['content'] = '\n    '.join(
            f'<section><h2>{values[heading]}</h2><p>{values[body]}</p></section>'
            for heading, body in sections
        )
        template = policy_template
    if kind in ('activity', 'node', 'software', 'spots', 'about'):
        values['messages'] = json.dumps({key: text[key] for key in keys}, ensure_ascii=False).replace('<', r'\u003c')
    (out / page_file(kind, code)).write_text(re.sub(r'\{\{(\w+)\}\}', lambda match: values[match[1]], template))


for code, (_, _, file) in languages.items():
    direction = 'ltr'
    texts = phrases
    build_format = 'Mojo · {release} build {build}'
    if code != 'en':
        build_format, *texts = (translations_dir / f'{code}.txt').read_text().strip().splitlines()
        assert len(texts) == len(phrases), (code, len(texts), len(phrases))
    translations = dict(zip(phrases, texts))
    assert {key for key in ('{release}', '{build}') if key in build_format} == {'{release}', '{build}'}
    records = (translations_dir / 'pages' / f'{code}.txt').read_text().strip().splitlines()
    assert len(records) == len(page_keys), (code, len(records), len(page_keys))
    page_text = dict(zip(page_keys, records))
    for kind in additional_pages:
        render_additional_page(kind, code, direction, page_text, translations)

    page = source
    start = page.index('<script type="application/ld+json">\n') + len('<script type="application/ld+json">\n')
    end = page.index('\n</script>', start)
    schema = json.loads(page[start:end])
    # Keep one project and site entity across all language URLs.
    schema['@graph'][0].pop('inLanguage')
    schema['@graph'][1]['description'] = translations[phrases[-1]]
    page = page[:start] + json.dumps(schema, indent=2, ensure_ascii=False) + page[end:]
    page = page.replace('<html lang="en">', f'<html lang="{code}" dir="{direction}">', 1)
    for old in sorted(phrases[:-1], key=len, reverse=True):
        if old in header_phrases:
            continue
        marker = f'@@{phrases.index(old)}@@'
        if old == 'DXSpider wiki':
            page = page.replace('>DXSpider wiki <span', '>' + marker + ' <span')
        else:
            assert old in page, (code, old)
            page = page.replace(old, marker)
    for i, value in enumerate(texts[:-1]):
        escaped = escape(value, quote=True).replace('&lt;code&gt;', '<code>').replace('&lt;/code&gt;', '</code>')
        page = page.replace(f'@@{i}@@', escaped)
    page = page.replace('{{header}}', site_header(code, 'home', page_text, translations), 1)
    page = page.replace('{{website_repo}}', website_repo)
    page = page.replace('{{website_repo_label}}', escape(page_text['website_repo_label']))
    page = page.replace('<pre><code>', '<pre dir="ltr"><code>', 1)
    page = page.replace('Mojo · v1.57 build 940</p>', build_format.format(
        release='<bdi id="mojo-release">v1.57</bdi>',
        build='<bdi id="mojo-build">940</bdi>') + '</p>', 1)
    page = page.replace(f'rel="canonical" href="{base_url}"', f'rel="canonical" href="{url(code)}"', 1)
    page = page.replace(f'property="og:url" content="{base_url}"', f'property="og:url" content="{url(code)}"', 1)
    page = page.replace('{{footer}}', site_footer(code, 'home', page_text, translations), 1)
    page = page.replace('</head>', '<script src="language.js" defer></script>\n</head>', 1)
    alternate = [f'<link rel="alternate" hreflang="{alt}" href="{url(alt)}">' for alt in languages]
    alternate.append(f'<link rel="alternate" hreflang="x-default" href="{base_url}">')
    page = page.replace('<meta name="theme-color"', '\n'.join(alternate) + '\n<meta name="theme-color"', 1)
    (out / ('index.html' if code == 'en' else file)).write_text(page)

sitemap = ET.Element('urlset', xmlns='http://www.sitemaps.org/schemas/sitemap/0.9')
for kind in ('home', *additional_pages):
    if kind == 'node':
        continue  # The detail template requires a callsign and has no indexable default.
    for code in languages:
        ET.SubElement(ET.SubElement(sitemap, 'url'), 'loc').text = base_url + page_file(kind, code).removeprefix('./')
ET.indent(sitemap)
(out / 'sitemap.xml').write_bytes(ET.tostring(sitemap, encoding='utf-8', xml_declaration=True) + b'\n')
(out / 'robots.txt').write_text(f'User-agent: *\nAllow: /\nSitemap: {base_url}sitemap.xml\n')
