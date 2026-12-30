/**
 * Verifies DOM IDs referenced by JS exist in AspireUnraid.page, and that every
 * apiCall('action') matches a server-side case handler in api.php / api_extra.php.
 */
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..', '..');
const pluginDir = path.join(root, 'source/usr/local/emhttp/plugins/aspire-unraid');
const page = fs.readFileSync(path.join(pluginDir, 'AspireUnraid.page'), 'utf8');
const jsDir = path.join(pluginDir, 'assets/js');
const jsFiles = [
  path.join(pluginDir, 'assets/app.js'),
  ...fs.readdirSync(jsDir).filter((f) => f.endsWith('.js')).map((f) => path.join(jsDir, f)),
];
const js = jsFiles.map((f) => fs.readFileSync(f, 'utf8')).join('\n');
const api = fs.readFileSync(path.join(pluginDir, 'include/api.php'), 'utf8') + '\n' + fs.readFileSync(path.join(pluginDir, 'include/api_extra.php'), 'utf8');

const domIds = new Set([...page.matchAll(/\bid="([^"]+)"/g)].map((m) => m[1]));
const jsIds = [...new Set([...js.matchAll(/getElementById\('([^']+)'\)/g)].map((m) => m[1]))];
const missingDom = jsIds.filter((id) => !domIds.has(id));
const apiCases = new Set([...api.matchAll(/case\s+'([^']+)'\s*:/g)].map((m) => m[1]));
const jsApis = [...new Set([...js.matchAll(/apiCall\(\s*'([^']+)'/g)].map((m) => m[1]))];
const missingApi = jsApis.filter((a) => !apiCases.has(a));

console.log({ domIds: domIds.size, jsIds: jsIds.length, missingDom, apiCases: apiCases.size, jsApis: jsApis.length, missingApi });
if (missingDom.length || missingApi.length) process.exit(1);
