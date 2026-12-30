'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = name => fs.readFileSync(path.join(__dirname, '..', name), 'utf8');

const pages = [
  ['activity.html', ['/activity/example', '/activity/7/example', '/activity.html?slug=example']],
  ['organiser.html', ['/organiser/example/', '/organiser/example', '/organiser.html?slug=example']],
  ['organiser-terms.html', ['/organiser/example/terms.html', '/exampleterms.html', '/organiser-terms.html?slug=example']],
];
const origin = 'https://staging.example.test';
for (const [file, routes] of pages) {
  const html = source(file);
  const links = [...html.matchAll(/\b(?:href|src)\s*=\s*["']([^"'<>]+)["']/gi)].map(m => m[1]);
  const local = links.filter(value => /^\/?[\w-]+\.html(?:[?#].*)?$/.test(value));
  assert(local.length > 0, file + ' has navigation links');
  for (const link of local) {
    assert(link.startsWith('/'), file + ' uses relative document URL ' + link);
    for (const route of routes) {
      assert.equal(new URL(link, origin + route).origin, origin);
      assert.equal(new URL(link, origin + route).pathname, link.split(/[?#]/)[0]);
    }
  }
  assert(!/<base\b/i.test(html), file + ' must not change fragment anchor behavior');
  for (const script of html.matchAll(/<script\b(?![^>]*\bsrc\s*=)[^>]*>([\s\S]*?)<\/script>/gi)) {
    new vm.Script(script[1], {filename: file});
  }
}
const activity = source('activity.html');
assert(activity.includes('href="/directory.html">← Back to activities'));
assert(activity.includes("window.location.href='/booking.html?slug='"));
assert(activity.includes('href="/consent.html"'));

const organiser = source('organiser.html');
assert(organiser.includes('return "/activity.html?slug="'));
assert(organiser.includes('const termsUrl = "/organiser/"'));
assert(organiser.includes('href="/help-support.html"'));
assert(organiser.includes('return "/images/logos/" + raw;'));
assert(organiser.includes('return "/" + raw;'));
const terms = source('organiser-terms.html');
assert(terms.includes('href="/organiser/'));
const helper = terms.match(/function bhOrganiserTermsSlug[\s\S]*?(?=\ndocument\.addEventListener)/);
assert(helper, 'terms slug resolver must be testable independently');
const context = { URLSearchParams };
vm.runInNewContext(helper[0], context);
for (const [route, query, expected] of [
  ['/organiser/example/terms.html', '', 'example'],
  ['/organiser/example/terms.html/', '', 'example'],
  ['/organiser/example%20group/terms.html', '', 'example group'],
  ['/organiser/example/terms.html', '?slug=other', 'example'],
  ['/exampleterms.html', '', 'example'],
  ['/organiser-terms.html', '?slug=example', 'example'],
  ['/organiser-terms.html', '', ''],
  ['/organiser/%ZZ/terms.html', '', ''],
  ['/unrelated/page.html', '?slug=example', ''],
]) {
  assert.equal(context.bhOrganiserTermsSlug(route, query), expected, route);
}
console.log('Public activity, organiser and terms pretty-route navigation tests passed.');
