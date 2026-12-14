'use strict';
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const path = require('node:path');
const events = {}, shown = [], opened = [], waits = [];
const scope = 'http://localhost/manager/public/';
const self = {
  registration: { scope, showNotification: async (title, options) => shown.push({ title, options }) },
  addEventListener: (name, fn) => { events[name] = fn; },
  skipWaiting: async () => {},
  clients: { claim: async () => {}, matchAll: async () => [], openWindow: async url => opened.push(url) },
};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../manager/public/push-sw.js'), 'utf8'), { self, URL });
const push = data => events.push({ data: { json: () => data }, waitUntil: promise => waits.push(promise) });
(async () => {
  push({ title: 'Aviso', body: 'Mensagem', url: `${scope}push_notification/open/42`, tag: 'delivery42' });
  push({ title: 'Forged', url: 'https://attacker.test/manager/public/push_notification/open/42' });
  push({ title: 'Wrong app', url: 'http://localhost/manager_main/public/push_notification/open/42' });
  push({ title: 'Malformed', url: 'http://[' });
  events.push({ data: { json: () => { throw Error('bad JSON'); } } });
  await Promise.all(waits);
  assert.equal(shown.length, 1, 'only the configured app scope may display a notification');
  assert.equal(shown[0].options.tag, 'delivery42', 'retry keeps delivery tag');
  assert.equal(shown[0].options.body, 'Mensagem');
  events.notificationclick({ notification: { close() {}, data: { url: `${scope}push_notification/open/42` } }, waitUntil: promise => waits.push(promise) });
  events.notificationclick({ notification: { close() {}, data: { url: 'https://attacker.test/' } }, waitUntil: promise => waits.push(promise) });
  await Promise.all(waits);
  assert.deepEqual(opened, [`${scope}push_notification/open/42`], 'click cannot navigate outside the app');
  assert.equal(events.fetch, undefined, 'authenticated pages are not intercepted or cached');
  console.log('Passed service worker scope, click, malformed payload and retry-tag checks.');
})().catch(error => { console.error(error); process.exitCode = 1; });
