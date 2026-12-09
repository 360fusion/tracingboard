// The public website's stylesheet (resources/css/site.css) only takes Tailwind classes from the files its @source lines
// name. This walks every file the public pages (and app.js) import and fails when one is not covered, so a class used
// on a lodge's website can never silently go missing.
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(path.dirname(new URL(import.meta.url).pathname), '../..');
const js = `${root}/resources/js`;
const cssDir = `${root}/resources/css`;

const resolve = (from, spec) => {
    const base = spec.startsWith('@/') ? `${js}/${spec.slice(2)}` : spec.startsWith('.') ? path.resolve(path.dirname(from), spec) : null;
    if (!base) return null;
    return [base, `${base}.js`, `${base}.vue`, `${base}/index.js`].find((c) => fs.existsSync(c) && fs.statSync(c).isFile()) ?? null;
};

const used = new Set();
const walk = (file) => {
    if (used.has(file) || file.endsWith('.css')) return;
    used.add(file);
    for (const [, spec] of fs.readFileSync(file, 'utf8').matchAll(/(?:\bfrom\s*|\bimport\s*\(\s*|\bimport\s+)['"]([^'"]+)['"]/g)) {
        const found = resolve(file, spec);
        if (found) walk(found);
    }
};
walk(`${js}/app.js`);
fs.readdirSync(`${js}/Pages/Public`).filter((f) => f.endsWith('.vue')).forEach((f) => walk(`${js}/Pages/Public/${f}`));

const covered = new Set();
for (const [, source] of fs.readFileSync(`${cssDir}/site.css`, 'utf8').matchAll(/@source '([^']+)';/g)) {
    const target = path.resolve(cssDir, source);
    const pattern = fs.existsSync(target) && fs.statSync(target).isDirectory() ? `${target}/**/*` : target;
    for (const file of fs.globSync(pattern)) covered.add(path.resolve(file));
}

const missing = [...used].filter((file) => !covered.has(file)).map((file) => path.relative(root, file));
if (missing.length) {
    console.error(`resources/css/site.css does not read these files the public website uses; add them to its @source lines:\n  ${missing.join('\n  ')}`);
    process.exit(1);
}
console.log(`site.css covers all ${used.size} files the public website is built from.`);
