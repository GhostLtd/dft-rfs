// Summarises `yarn npm audit --all --recursive --json` for the CI job summary (see docs/CI.md).
//
// Usage: node yarn-audit-summary.mjs <label> <audit-json-file> <audit-exit-status>
//
// A high or critical advisory fails the job, unless it's in .github/yarn-audit-exceptions.json with an expiry date
// that hasn't passed; moderate and lower are listed but don't. An audit that didn't run (a non-zero exit with no
// advisories, or output that can't be parsed) fails it too, so that a broken audit never looks like "no
// vulnerabilities", and so does an exceptions file that can't be read, so a typo can't hide an advisory.
import { appendFileSync, readFileSync } from 'node:fs';

const [label, file, statusArg] = process.argv.slice(2);
if (label === undefined || file === undefined || statusArg === undefined) {
    console.error('usage: yarn-audit-summary.mjs <label> <audit-json-file> <audit-exit-status>');
    process.exit(2);
}
const status = Number(statusArg);

const fail = (message) => {
    console.error(`::error title=yarn npm audit (${label})::${message}`);
    process.exit(1);
};

// Accepted advisories, each with why and until when (see docs/CI.md): [{"id", "package", "reason", "until"}]
const exceptionsFile = new URL('../yarn-audit-exceptions.json', import.meta.url);
let exceptions;
try {
    exceptions = JSON.parse(readFileSync(exceptionsFile, 'utf8'));
} catch (error) {
    fail(`exceptions file ${exceptionsFile.pathname} can't be read: ${error.message}`);
}
if (!Array.isArray(exceptions)) {
    fail('exceptions file must be a JSON array');
}
const today = new Date().toISOString().slice(0, 10);
const acceptedUntil = new Map();
for (const exception of exceptions) {
    const { id, package: name, reason, until } = exception ?? {};
    if (!Number.isInteger(id) || typeof name !== 'string' || typeof reason !== 'string' || reason.trim() === ''
        || typeof until !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(until) || Number.isNaN(Date.parse(until))) {
        fail(`invalid exception (needs a numeric id, package, reason and until as YYYY-MM-DD): ${JSON.stringify(exception)}`);
    }
    if (until >= today) {
        acceptedUntil.set(id, until);
    } else {
        console.log(`::warning title=yarn npm audit (${label})::exception for advisory ${id} (${name}) expired on ${until}`);
    }
}

const blocking = ['critical', 'high'];
const advisories = [];
const lines = readFileSync(file, 'utf8').split('\n').filter((line) => line.trim() !== '');
for (const line of lines) {
    let entry;
    try {
        entry = JSON.parse(line);
    } catch {
        fail(`audit did not run: unparseable output: ${line.slice(0, 200)}`);
    }
    // Yarn's own messages (as opposed to advisories): {"type": "info"|"warning"|"error", "data": "..."}
    if (entry?.type === 'info' || entry?.type === 'warning') {
        console.log(`yarn: ${entry.data ?? line}`);
        continue;
    }
    if (entry?.type === 'error') {
        fail(`audit did not run: ${entry.data ?? line}`);
    }
    const details = entry?.children;
    if (typeof entry?.value !== 'string' || typeof details?.Severity !== 'string') {
        fail(`audit did not run: unexpected output: ${line.slice(0, 200)}`);
    }
    advisories.push({
        id: details.ID,
        package: entry.value,
        severity: details.Severity,
        issue: String(details.Issue ?? ''),
        url: String(details.URL ?? ''),
        versions: String(details['Vulnerable Versions'] ?? ''),
    });
}

if (status !== 0 && advisories.length === 0) {
    fail(`audit did not run (exit status ${status}, no advisories reported)`);
}

const order = ['critical', 'high', 'moderate', 'low', 'info'];
const rank = (severity) => (order.includes(severity) ? order.indexOf(severity) : order.length);
advisories.sort((a, b) => rank(a.severity) - rank(b.severity) || a.package.localeCompare(b.package));

const counts = {};
for (const { severity } of advisories) {
    counts[severity] = (counts[severity] ?? 0) + 1;
}
const countText = Object.keys(counts)
    .sort((a, b) => rank(a) - rank(b))
    .map((severity) => `${counts[severity]} ${severity}`)
    .join(', ');

const cell = (text) => text.replaceAll('|', '\\|').replaceAll('\n', ' ');
let summary = `### yarn npm audit: ${label}\n\n`;
if (advisories.length === 0) {
    summary += 'No advisories.\n\n';
} else {
    summary += `${advisories.length} advisories: ${countText}. High and critical fail the job unless accepted (see docs/CI.md).\n\n`;
    summary += '| Severity | Package | Vulnerable versions | Issue | ID | Status |\n|---|---|---|---|---|---|\n';
    for (const a of advisories) {
        const until = acceptedUntil.get(a.id);
        const verdict = until !== undefined ? `accepted until ${until}` : (blocking.includes(a.severity) ? '**fails the job**' : 'reported');
        summary += `| ${a.severity} | ${cell(a.package)} | ${cell(a.versions)} | [${cell(a.issue)}](${a.url}) | ${a.id} | ${verdict} |\n`;
    }
    summary += '\n';
}

console.log(summary);
if (process.env.GITHUB_STEP_SUMMARY) {
    appendFileSync(process.env.GITHUB_STEP_SUMMARY, summary);
}
if (advisories.length > 0) {
    console.log(`::warning title=yarn npm audit (${label})::${advisories.length} advisories: ${countText}`);
}
// Only for advisories this audit reported: the file is shared with the screenshot tool's audit
for (const [id, until] of acceptedUntil) {
    if (!advisories.some((a) => a.id === id)) {
        console.log(`yarn: exception for advisory ${id} (until ${until}) matches nothing here`);
    }
}
const failing = advisories.filter((a) => blocking.includes(a.severity) && !acceptedUntil.has(a.id));
if (failing.length > 0) {
    fail(`${failing.length} high or critical advisories: ${[...new Set(failing.map((a) => `${a.package} (${a.id})`))].join(', ')}. `
        + 'Update the package, or accept the advisory in .github/yarn-audit-exceptions.json (see docs/CI.md)');
}
