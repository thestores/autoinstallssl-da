"""i18n.py - checks the DirectAdmin plugin's own translations (DA-24).

Every text the DA code translates (Lang::t / $t / $th / $tr with a literal) must be in the shared core's
locales/<code>.php or in this repository's locales/<code>.php, and this repository's file holds only texts the core's
file lacks (no unused or doubled entries). Run from the repository root: python tools/i18n.py
"""
import glob, re, subprocess, sys

LIT = r"'((?:[^'\\]|\\.)*)'"
lock = dict(l.strip().split('=', 1) for l in open('core.lock', encoding='utf-8') if '=' in l)
repo = lock['CORE_REPO'].replace('/c/', 'C:/', 1) if lock['CORE_REPO'].startswith('/c/') else lock['CORE_REPO']

def entries(text):
    return set(m.group(1) for m in re.finditer(r"^\s*" + LIT + r"\s*=>", text, re.M))

used = set()
for f in glob.glob('lib/DirectAdmin/*.php') + glob.glob('user/*') + glob.glob('bin/*.php') + glob.glob('templates/directadmin/*.php'):
    for m in re.finditer(r"(?:Lang::t|\$t|\$th|\$tr)\(\s*" + LIT, open(f, encoding='utf-8').read()):
        used.add(m.group(1))

bad = 0
for own in glob.glob('locales/*.php'):
    code = own.replace('\\', '/').split('/')[-1][:-4]
    core = entries(subprocess.run(['git', '-C', repo, 'show', lock['CORE_REF'] + ':locales/' + code + '.php'], capture_output=True, text=True, encoding='utf-8').stdout)
    mine = entries(open(own, encoding='utf-8').read())
    for k in sorted(used - core - mine):
        print(code + ' missing: ' + k); bad += 1
    for k in sorted(mine - (used - core)):
        print(code + ' not needed (unused or in the core): ' + k); bad += 1
print('i18n: ' + ('OK' if bad == 0 else str(bad) + ' problem(s)'))
sys.exit(1 if bad else 0)
