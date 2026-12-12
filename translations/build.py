from html import escape
import json
from pathlib import Path

translations_dir = Path(__file__).resolve().parent
out = translations_dir.parent / 'public'
source = (translations_dir / 'english-base.html').read_text()
base_url = 'https://www.dxspider.net/'
languages = {
    'en': ('English', 'gb', './'), 'zh-Hans': ('简体中文', 'cn', 'zh-hans.html'),
    'hi': ('हिन्दी', 'in', 'hi.html'), 'es': ('Español', 'es', 'es.html'),
    'ar': ('العربية', 'sa', 'ar.html'), 'fr': ('Français', 'fr', 'fr.html'),
    'bn': ('বাংলা', 'bd', 'bn.html'), 'pt': ('Português', 'br', 'pt.html'),
    'id': ('Bahasa Indonesia', 'id', 'id.html'), 'ur': ('اردو', 'pk', 'ur.html'),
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
    'en': 'Language', 'zh-Hans': '语言', 'hi': 'भाषा', 'es': 'Idioma', 'ar': 'اللغة',
    'fr': 'Langue', 'bn': 'ভাষা', 'pt': 'Idioma', 'id': 'Bahasa', 'ur': 'زبان',
}

def url(code):
    return base_url + ('' if code == 'en' else languages[code][2])

for code, (name, flag, file) in languages.items():
    direction = 'rtl' if code in {'ar', 'ur'} else 'ltr'
    texts = phrases
    build_format = 'Mojo · {release} build {build}'
    if code != 'en':
        build_format, *texts = (translations_dir / f'{code}.txt').read_text().strip().splitlines()
        assert len(texts) == len(phrases), (code, len(texts), len(phrases))
    translations = dict(zip(phrases, texts))
    assert {key for key in ('{release}', '{build}') if key in build_format} == {'{release}', '{build}'}
    summary = f'<span class="visually-hidden">{language_label[code]}: </span><img src="flags/{flag}.png" alt="" width="20" height="14"> <span lang="{code}" dir="auto">{name}</span>'
    choices = []
    for other, (other_name, other_flag, href) in languages.items():
        active = ' aria-current="page"' if other == code else ''
        choices.append(f'          <li><a href="{href}" data-language-page hreflang="{other}" lang="{other}"{active}><img src="flags/{other_flag}.png" alt="" width="20" height="14"> <bdi>{other_name}</bdi></a></li>')
    menu = '\n'.join([
        '      <details class="language-picker">', f'        <summary>{summary}</summary>',
        '        <ul>', *choices, '        </ul>', '      </details>',
    ])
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
        marker = f'@@{phrases.index(old)}@@'
        # Short labels are also substrings in other labels and prose.
        if old in ('Main', 'Release', 'Operators', 'Sysops', 'Support'):
            for left, right in [('>', '<'), ('aria-label="', '"')]:
                page = page.replace(left + old + right, left + marker + right)
        elif old == 'DXSpider wiki':
            page = page.replace('>DXSpider wiki <span', '>' + marker + ' <span')
        else:
            assert old in page, (code, old)
            page = page.replace(old, marker)
    for i, value in enumerate(texts[:-1]):
        escaped = escape(value, quote=True).replace('&lt;code&gt;', '<code>').replace('&lt;/code&gt;', '</code>')
        page = page.replace(f'@@{i}@@', escaped)
    page = page.replace('    </nav>\n', '    </nav>\n' + menu + '\n', 1)
    page = page.replace('<pre><code>', '<pre dir="ltr"><code>', 1)
    page = page.replace('Mojo · v1.57 build 940</p>', build_format.format(
        release='<bdi id="mojo-release">v1.57</bdi>',
        build='<bdi id="mojo-build">940</bdi>') + '</p>', 1)
    page = page.replace(f'rel="canonical" href="{base_url}"', f'rel="canonical" href="{url(code)}"', 1)
    page = page.replace(f'property="og:url" content="{base_url}"', f'property="og:url" content="{url(code)}"', 1)
    alternate = [f'<link rel="alternate" hreflang="{alt}" href="{url(alt)}">' for alt in languages]
    alternate.append(f'<link rel="alternate" hreflang="x-default" href="{base_url}">')
    page = page.replace('<meta name="theme-color"', '\n'.join(alternate) + '\n<meta name="theme-color"', 1)
    (out / ('index.html' if code == 'en' else file)).write_text(page)
