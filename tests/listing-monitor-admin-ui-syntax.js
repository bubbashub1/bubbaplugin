const fs = require('node:fs');
for (const file of ['admin/admin-listing-monitor.html', 'admin/admin-listing-monitor-settings.html']) {
  const html = fs.readFileSync(file, 'utf8');
  const scripts = [...html.matchAll(/<script>([\s\S]*?)<\/script>/g)];
  if (!scripts.length) throw new Error('Inline script was not found in ' + file);
  for (const match of scripts) {
    // Compile only; browser code is not executed in this test.
    new Function(match[1]);
  }
}
process.stdout.write('Listing Monitor admin inline JavaScript syntax passed.\n');
