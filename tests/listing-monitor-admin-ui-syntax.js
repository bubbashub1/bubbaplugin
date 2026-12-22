const fs = require('node:fs');
const html = fs.readFileSync('admin/admin-listing-monitor.html', 'utf8');
const scripts = [...html.matchAll(/<script>([\\s\\S]*?)<\\/script>/g)];
if (!scripts.length) throw new Error('Listing Monitor inline script was not found.');
for (const match of scripts) {
  // Compile only; browser code is not executed in this test.
  new Function(match[1]);
}
process.stdout.write('Listing Monitor admin inline JavaScript syntax passed.\\n');
