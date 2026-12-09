// When events.js adds the Umami tracker to the page, against a stand-in DOM:
//   node tests/umami-delay.cjs
//
// Delayed loading waits for the first interaction, consent for the banner's
// yes, both for both; with neither the tag is in the page already and
// events.js adds nothing.
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'assets', 'umami', 'events.js'), 'utf8');
let failures = 0;
function check(name, ok) {
  console.log((ok ? 'ok   ' : 'FAIL ') + name);
  if (!ok) failures++;
}

function target() {
  const listeners = {};
  return {
    listeners,
    addEventListener(type, fn) {
      (listeners[type] = listeners[type] || []).push(fn);
    },
    removeEventListener(type, fn) {
      listeners[type] = (listeners[type] || []).filter((f) => f !== fn);
    },
    fire(type, event = {}) {
      (listeners[type] || []).slice().forEach((fn) => fn({ type, target: null, ...event }));
    },
  };
}

/** Runs events.js with the given config; returns the window and the tags it appended. */
function run(config) {
  const appended = [];
  const window = target();
  const document = target();
  Object.assign(document, {
    readyState: 'complete',
    cookie: '',
    head: { appendChild: (el) => appended.push(el) },
    body: {},
    documentElement: {},
    createElement: () => ({ attributes: {}, setAttribute(name, value) { this.attributes[name] = value; } }),
    querySelector: () => null,
    querySelectorAll: () => [],
  });
  Object.assign(window, {
    document,
    location: { protocol: 'https:', hostname: 'example.fi', href: 'https://example.fi/', pathname: '/' },
    valolinkUmamiConfig: { events: {}, page: {}, rules: [], cookie: 'c', ...config },
  });
  window.window = window;
  vm.runInNewContext(source, {
    window, document, location: window.location, console,
    setTimeout: (fn) => fn(), MutationObserver: class { observe() {} }, URL,
  });
  return { window, appended };
}

/** The tracker arrives: window.umami exists and the tag's onload fires. */
function load(page, sent) {
  page.window.umami = { track: (name) => sent.push(name) };
  page.appended[0].onload();
}

const tracker = { src: 'https://cdn.valolink.fi/script.js', attributes: { 'data-website-id': 'x' } };

// Neither: the tag is printed by PHP.
let page = run({ consent: 'none', delay: false });
page.window.fire('scroll');
check('no delay, no consent: events.js adds no tag', page.appended.length === 0);
check('no delay: no interaction listeners left on the page', Object.values(page.window.listeners).flat().length === 0);

// Delay only.
page = run({ consent: 'none', delay: true, tracker });
check('delay: nothing before an interaction', page.appended.length === 0);
page.window.ValolinkUmami.track('early_event', {});
page.window.fire('mousemove');
check('delay: tag added at the first interaction', page.appended.length === 1 && page.appended[0].src === tracker.src);
check('delay: tag carries the tracker attributes', page.appended[0].attributes['data-website-id'] === 'x');
page.window.fire('scroll');
page.window.fire('click');
check('delay: added once', page.appended.length === 1);
check('delay: listeners removed', ['scroll', 'mousemove', 'touchstart', 'keydown', 'click'].every((t) => (page.window.listeners[t] || []).length === 0));
const sent = [];
load(page, sent);
check('delay: an event from before the tracker is sent once it loads', sent.join() === 'early_event');

// Delay and consent: both are needed, in either order.
page = run({ consent: 'auto', delay: true, tracker });
page.window.fire('touchstart');
check('delay + consent: interaction alone adds nothing', page.appended.length === 0);
page.window.wp_has_consent = () => true;
page.window.document.fire('wp_listen_for_consent_change', { detail: { statistics: 'allow' } });
check('delay + consent: consent after the interaction adds the tag', page.appended.length === 1);

page = run({ consent: 'auto', delay: true, tracker });
page.window.wp_has_consent = () => true;
page.window.document.fire('wp_listen_for_consent_change', { detail: { statistics: 'allow' } });
check('delay + consent: consent alone adds nothing', page.appended.length === 0);
page.window.fire('keydown');
check('delay + consent: the interaction after consent adds the tag', page.appended.length === 1);

// Consent only: as before.
page = run({ consent: 'auto', delay: false, tracker });
check('consent: nothing before consent', page.appended.length === 0);
page.window.wp_has_consent = () => true;
page.window.document.fire('wp_listen_for_consent_change', { detail: { statistics: 'allow' } });
check('consent: tag added at consent, no interaction needed', page.appended.length === 1);

console.log(failures === 0 ? '\nall passed' : `\n${failures} failed`);
process.exit(failures === 0 ? 0 : 1);
