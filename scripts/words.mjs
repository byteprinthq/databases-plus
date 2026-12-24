// Every language has the same words, none is empty, and names in them (:name) are not lost. Every word used in src exists.
import { readdirSync, readFileSync } from 'node:fs';

const read = (path) => {
    const words = new Map();
    const stack = [];
    for (const line of readFileSync(path, 'utf8').split('\n')) {
        const open = line.match(/^\s*'([^']+)'\s*=>\s*\[\s*$/);
        const word = line.match(/^\s*'([^']+)'\s*=>\s*(['"])(.*)\2,\s*$/);
        if (open) stack.push(open[1]);
        else if (word) words.set([...stack, word[1]].join('.'), word[3]);
        else if (/^\s*\],/.test(line)) stack.pop();
    }
    return words;
};
// "one=:count row|other=:count rows": the names have to be in the form for all other numbers.
const forms = (text) => (/^\w+=/.test(text) ? Object.fromEntries(text.split('|').map((form) => [form.slice(0, form.indexOf('=')), form.slice(form.indexOf('=') + 1)])) : null);
const names = (text) => [...new Set((forms(text)?.other ?? text).match(/:[a-z_]+/gi) ?? [])].sort().join();
const problems = [];
const languages = ['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh-Hans'];
for (const base of ['resources/lang', 'resources/activity']) for (const group of readdirSync(`${base}/en`)) {
    const english = read(`${base}/en/${group}`);
    if (!english.size) problems.push(`en/${group}: no words found, one word per line is needed`);
    for (const language of languages) {
        let words = new Map();
        try {
            words = read(`${base}/${language}/${group}`);
        } catch {}
        for (const [key, text] of english) {
            if (!words.get(key)?.trim()) problems.push(`${language}/${group}: ${key} is missing`);
            else if (names(words.get(key)) !== names(text)) problems.push(`${language}/${group}: ${key} has other names in it than English`);
        }
        for (const [key, text] of words) {
            // French and Spanish have a form for millions, which reads like the one for all others here.
            const lacks = forms(text) && new Intl.PluralRules(language).resolvedOptions().pluralCategories.filter((form) => !forms(text)[form] && !(form === 'many' && /^(fr|es)$/.test(language)));
            if (lacks?.length) problems.push(`${language}/${group}: ${key} lacks the form for ${lacks.join(', ')}`);
        }
        for (const key of words.keys()) if (!english.has(key)) problems.push(`${language}/${group}: ${key} is not in English`);
        for (const [key, text] of words) if (/[—→]| · /.test(text)) problems.push(`${language}/${group}: ${key} holds a dash, arrow or dot we do not use`);
    }
}
// The panel itself only knows two letters, so Chinese lies there twice.
for (const kind of ['lang', 'activity']) for (const group of readdirSync(`resources/${kind}/zh-Hans`)) if (readFileSync(`resources/${kind}/zh/${group}`, 'utf8') !== readFileSync(`resources/${kind}/zh-Hans/${group}`, 'utf8')) problems.push(`${kind}/zh/${group} is not the same as in zh-Hans`);
const english = read('resources/lang/en/ui.php');
for (const file of readdirSync('src', { recursive: true }).filter((name) => /\.tsx?$/.test(name))) {
    for (const [, key] of readFileSync(`src/${file}`, 'utf8').matchAll(/\b(?:t|many)\('([\w.]+)'/g)) if (!english.has(key) && !english.has(`${key}_one`)) problems.push(`src/${file}: ${key} is in no language`);
}
problems.forEach((one) => console.error(one));
console.log(problems.length ? `${problems.length} to fix` : `${english.size} words in ${languages.length} languages`);
process.exitCode = problems.length ? 1 : 0;
