"""Check changed Laravel messages and newly added literal UI text against the release base."""
import collections
import functools
import json
import pathlib
import re
import subprocess
import sys

base = sys.argv[1]
target = sys.argv[2] if len(sys.argv) > 2 else None
def git(*args):
    return subprocess.check_output(['git', *args], text=True)
def read_candidate(path):
    if target:
        r = subprocess.run(['git', 'show', f'{target}:{path}'], capture_output=True, text=True)
        return r.stdout if r.returncode == 0 else None
    return path.read_text() if path.is_file() else None
root = pathlib.Path.cwd()
catalog = pathlib.Path('resources/lang' if (root / 'resources/lang/en').is_dir() else 'lang')
SOURCE, PATTERN = ('app/Services/Preferences/AccountPreferenceSync.php', 'LOCALES\\s*=\\s*\\[(.*?)\\]')
config = read_candidate(pathlib.Path(SOURCE))
locales = re.findall(r"'([a-z]{2})'", re.search(PATTERN, config, re.S)[1])
assert 'en' in locales and len(locales) == len(set(locales))
def flatten(value, prefix=()):
    if isinstance(value, dict):
        for key, child in value.items():
            yield from flatten(child, prefix + (key,))
    elif isinstance(value, list):
        for i, child in enumerate(value):
            yield from flatten(child, prefix + (str(i),))
    else:
        yield prefix, value

def php_entries(source):
    """Read literal array entries without executing repository code (including require expressions)."""
    lexer = 'foreach(token_get_all(stream_get_contents(STDIN)) as $t){if(is_array($t)){if(in_array($t[0],[T_WHITESPACE,T_COMMENT,T_DOC_COMMENT,T_OPEN_TAG]))continue;$out[]=$t[1];}else{$out[]=$t;}}echo json_encode($out??[],JSON_THROW_ON_ERROR);'
    tokens = json.loads(subprocess.run(['php','-r',lexer],input=source,text=True,capture_output=True,check=True).stdout)
    scopes = []
    entries = {}
    literal = lambda t: len(t) >= 2 and t[0] in ("'", '"') and t[-1] == t[0]
    def decode(t):
        return t[1:-1].replace('\\'+t[0],t[0]).replace('\\\\','\\')
    for i, t in enumerate(tokens):
        if t in ('[','('):
            j = i-1 if i and tokens[i-1].lower()=='array' else i  # `array (` as well as `[`
            key = decode(tokens[j-2]) if j >= 2 and tokens[j-1]=='=>' and literal(tokens[j-2]) else None
            scopes.append(key)
        elif t in (']',')') and scopes:
            scopes.pop()
        elif t == '=>' and i and i+1 < len(tokens) and literal(tokens[i-1]) and literal(tokens[i+1]):
            entries[tuple(k for k in scopes if k is not None)+(decode(tokens[i-1]),)] = decode(tokens[i+1])
    return entries

@functools.lru_cache(None)
def messages(path, previous=False):
    if previous:
        result = subprocess.run(['git', 'show', f'{base}:{path}'], capture_output=True, text=True)
        if result.returncode:
            return {}
        source = result.stdout
    else:
        source = read_candidate(path)
        if source is None:
            return {}
    if path.suffix == '.php':
        return php_entries(source)
    return dict(flatten(json.loads(source)))

def placeholders(value):
    return collections.Counter(re.findall(r'(?<!\w):[a-zA-Z_]\w*|\{\{?\w+\}?\}|%(?:\d+\$)?[sdf]',value))

groups = collections.defaultdict(set)
errors = []
for name in git('diff','--name-only',base,*([target] if target else []),'--',str(catalog)).splitlines():
    p = pathlib.Path(name)
    relative = p.relative_to(catalog)
    locale = relative.parts[0].removesuffix('.json')
    if locale not in locales or p.suffix not in ('.php','.json'):
        continue
    new, old = messages(p), messages(p, True)
    group = relative.parts[1:]
    groups[group].update(k for k in old.keys() | new.keys() if old.get(k) != new.get(k))
for group, keys in groups.items():
    def path(locale):
        return catalog.joinpath(locale,*group) if group else catalog / (locale+'.json')
    english = messages(path('en'))
    for key in keys:
        reference = english.get(key)
        if not isinstance(reference,str):
            if not any(key in messages(path(locale)) for locale in locales):
                continue
            if group:
                errors.append(f'{path("en")} {".".join(key)}: missing English source entry')
                continue
            reference = key[-1]
        for locale in locales:
            value = messages(path(locale)).get(key)
            if locale == 'en' and not group and value is None:
                value = reference
            if not isinstance(value,str) or not value.strip() or placeholders(reference) != placeholders(value):
                errors.append(f'{path(locale)} {".".join(key)}: missing, empty, or mismatched placeholders')

frontend = pathlib.Path('resources/js/solastock/i18n/locales')
@functools.lru_cache(None)
def interface_messages(locale):
    """Arabic has no JSON file: it lives beside English in the JS modules, so read it as the app does."""
    if locale != 'ar':
        return messages(frontend/(locale+'.json'))
    if target and git('rev-parse','HEAD').strip() != git('rev-parse',target).strip():
        sys.exit('Run the check from a checkout of the release commit')
    code = "import('./resources/js/solastock/i18n/index.js').then(m => console.log(JSON.stringify(m.dictionaries.ar)))"
    out = subprocess.run(['node','--no-warnings','-e',code],capture_output=True,text=True,check=True).stdout
    return dict(flatten(json.loads(out)))
changed = set()
for file in git('diff','--name-only',base,*([target] if target else []),'--',str(frontend)).splitlines():
    p = pathlib.Path(file)
    if p.suffix != '.json' or p.stem not in locales:
        continue
    before, after = messages(p, True), messages(p)
    changed.update(k for k in before.keys() | after.keys() if before.get(k) != after.get(k))
for key in changed:
    reference = messages(frontend/'en.json').get(key)
    if reference is None and any(key in messages(frontend/(locale+'.json')) for locale in locales):
        errors.append(f'{frontend}/en.json {".".join(key)}: missing English source entry')
    if isinstance(reference,str):
        for locale in locales:
            p = frontend/(locale+'.json')
            value = interface_messages(locale).get(key)
            if not isinstance(value,str) or not value.strip() or placeholders(value) != placeholders(reference):
                errors.append(f'{p} {".".join(key)}: missing, empty, or mismatched placeholders')

# Check newly referenced Laravel group keys even when no catalog was edited.
# Composite catalogs can be assembled by PHP at runtime; leave those to the
# app's runtime tests instead of executing candidate PHP during this check.
lookup = re.compile(r"""(?:@lang|\b__|\btrans_choice|\btrans)\(\s*['"]([a-z][\w/-]*\.[\w.-]+)['"]\s*[,)]""")
new_keys = set()
for filename in git('diff','--name-only',base,*([target] if target else []),'--','app','resources/views','routes').splitlines():
    p = pathlib.Path(filename)
    if p.suffix != '.php':
        continue
    candidate_source = read_candidate(p)
    if candidate_source:
        prior = subprocess.run(['git','show',f'{base}:{p}'],capture_output=True,text=True)
        new_keys.update(set(lookup.findall(candidate_source)) - set(lookup.findall(prior.stdout)))
for key in sorted(new_keys):
    reference = None
    group, item = key.split('.',1)
    for locale in locales:
        p = catalog/locale/(group+'.php')
        value = messages(p).get(tuple(item.split('.')))
        if value is None:
            source = read_candidate(p) or ''
            if re.search(r'\b(require|include|array_merge|array_replace|json_decode)\b',source):
                continue
        if not isinstance(value,str) or not value.strip():
            errors.append(f'{p} {key}: newly referenced translation is missing or empty')
        elif locale == 'en':
            reference = value
        elif reference is not None and placeholders(reference) != placeholders(value):
            errors.append(f'{p} {key}: mismatched placeholders')

diff = git('diff','--unified=0',base,*([target] if target else []),'--','*.blade.php','*.tsx','*.jsx','*.vue')
for line in diff.splitlines():
    if line.startswith('+++ '):
        file = line[4:]
    elif line.startswith('+') and re.search(r'<(?:button|label|h[1-6]|option)\b[^>]*>\s*[A-Za-z][^<>{}]*</|(?:placeholder|aria-label|title)="[A-Za-z][^"{}]*"',line):
        errors.append(f'{file}: localize new literal interface text: {line[:160]}')
if errors:
    sys.exit('\n'.join(sorted(set(errors))))
print('Changed localization checks passed for', ', '.join(locales))
