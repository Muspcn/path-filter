// scratch audit v2: resolve relative links against the Windows project root.
const fs = require('fs');
const p = require('path');

const root = 'D:\\个人开源项目\\PathFilter';
const docs = ['ACCEPTANCE.md', 'ACCEPTANCE.en.md', 'ACCEPTANCE.ja.md', 'README.md', 'README.en.md', 'README.ja.md'];

let broken = 0;
for (const doc of docs) {
    const text = fs.readFileSync(p.join(root, doc), 'utf8');
    const bad = [];
    text.split(/\r?\n/).forEach((line, i) => {
        for (const m of line.matchAll(/\]\(([^)\s]+)\)/g)) {
            const raw = m[1];
            if (/^https?:/.test(raw) || raw.startsWith('#')) continue;
            let target = raw.startsWith('file://') ? decodeURIComponent(raw.slice(7).replace(/^\//, '')) : raw;
            target = target.replace(/[#?].*$/, '');
            const abs = p.win32.isAbsolute(target) ? target : p.win32.join(root, target);
            if (!fs.existsSync(abs)) bad.push(`line ${i + 1}: ${raw} -> ${abs}`);
        }
    });
    broken += bad.length;
    console.log(bad.length ? `[BROKEN] ${doc}\n  ${bad.join('\n  ')}` : `[ok links] ${doc} (${(text.match(/\]\([^)\s]+\)/g) || []).length} links)`);
}
console.log(`\nbroken total: ${broken}`);
console.log('LICENSE exists:', fs.existsSync(p.join(root, 'LICENSE')));
console.log('ls root:', fs.readdirSync(root).join(', '));
