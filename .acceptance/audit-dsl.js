// scratch audit: Structurizr DSL grammar heuristics (positional token limits, no PlantUML arrows).
const fs = require('fs');
const lines = fs.readFileSync('D:\\个人开源项目\\PathFilter\\docs\\architecture\\pathfilter-c4.dsl', 'utf8').split(/\r?\n/);
const max = { person: 3, softwareSystem: 3, container: 4, component: 4 };
const issues = [];
const ids = new Set();
const relRefs = [];

lines.forEach((line, i) => {
    const n = i + 1;
    if (/^\s*[#$]/.test(line)) return;

    const decl = line.match(/^\s*([A-Za-z_][\w.]*)\s*=\s*(person|softwareSystem|container|component)\s+(.*)$/);
    if (decl) {
        ids.add(decl[1]);
        const toks = (decl[3].match(/"(?:[^"\\]|\\.)*"/g) || []).length;
        if (toks > max[decl[2]]) issues.push(`line ${n}: ${decl[2]} uses ${toks} positional strings (max ${max[decl[2]]})`);
    }

    const rel = line.match(/^\s*([\w.]+)\s*->\s*([\w.]+)(.*)$/);
    if (rel) {
        relRefs.push([n, rel[1], rel[2]]);
        const rest = rel[3];
        const toks = (rest.match(/"(?:[^"\\]|\\.)*"/g) || []).length;
        if (toks > 3) issues.push(`line ${n}: relationship uses ${toks} positional strings (max 3)`);
    } else if (/->>|-->>|-\.->|<\|-|\|\*>|\[person|\[component|\[softwareSystem|\[container/.test(line)) {
        issues.push(`line ${n}: non-Structurizr arrow/bracket syntax: ${line.trim()}`);
    }
});

for (const [n, from, to] of relRefs) {
    for (const ref of [from, to]) {
        const root = ref.split('.')[0];
        if (!ids.has(ref) && !ids.has(root)) issues.push(`line ${n}: unknown element reference "${ref}"`);
    }
}

const opens = (lines.join('\n').match(/\{/g) || []).length;
const closes = (lines.join('\n').match(/\}/g) || []).length;
if (opens !== closes) issues.push(`brace mismatch: ${opens} open vs ${closes} close`);

console.log(`elements declared: ${ids.size}, relationships: ${relRefs.length}, braces balanced: ${opens === closes}`);
console.log(issues.length ? issues.join('\n') : 'DSL heuristics: OK');
