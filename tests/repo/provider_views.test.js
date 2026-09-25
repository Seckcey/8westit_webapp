'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const vm = require('node:vm');
const source = readFileSync('portal/public/assets/js/provider-views.js', 'utf8');

function element(values = {}) {
  return Object.assign({listeners:{}, attributes:{}, value:'', hidden:false, children:[],
    addEventListener(name, fn) { this.listeners[name] = fn; },
    setAttribute(name, value) { this.attributes[name] = value; },
    removeAttribute(name) { delete this.attributes[name]; },
    append(node) { this.children.push(node); },
    remove() { this.removed = true; },
    focus() { this.focused = true; },
  }, values);
}

function setup() {
  const nodes = Object.fromEntries(['search','filter','count','empty','reset','filters'].map(key => [key, element()]));
  nodes.filter.value = 'all'; nodes.filters.hidden = true;
  const rows = [
    element({dataset:{providerSearchText:'Headquarters Acme',providerState:'mapped'}}),
    element({dataset:{providerSearchText:'Branch office',providerState:'unmapped'}}),
    element({dataset:{providerSearchText:'Acme',providerState:'missing'}}),
  ];
  const directory = {querySelector: selector => nodes[selector.slice(15, -1)], querySelectorAll: () => rows};
  const form = element();
  const window = element();
  const document = {
    querySelectorAll: selector => selector === '[data-provider-directory]' ? [directory] : [form],
    createElement: () => element(),
  };
  vm.runInNewContext(source, {document, window});
  return {nodes,rows,form,window};
}

test('site filters combine text and mapping state, preserve missing sites, and reset accessibly', () => {
  const {nodes,rows} = setup();
  assert.equal(nodes.filters.hidden, false);
  assert.equal(nodes.count.textContent, '3 of 3 saved sites shown');
  nodes.search.value = ' ACME '; nodes.search.listeners.input();
  assert.deepEqual(rows.map(row => row.hidden), [false,true,false]);
  nodes.filter.value = 'missing'; nodes.filter.listeners.change();
  assert.deepEqual(rows.map(row => row.hidden), [true,true,false]);
  nodes.filter.value = 'unmapped'; nodes.filter.listeners.change();
  assert.equal(nodes.empty.hidden, false);
  assert.equal(nodes.count.textContent, '0 of 3 saved sites shown');
  nodes.reset.listeners.click();
  assert.deepEqual(rows.map(row => row.hidden), [false,false,false]);
  assert.equal(nodes.empty.hidden, true);
  assert.equal(nodes.search.focused, true);
});

test('cancelled confirmation never locks a form; accepted submission is pending, not success', () => {
  const {form} = setup();
  const button = element({textContent:'Remove connection'});
  form.listeners.submit({defaultPrevented:true,submitter:button});
  assert.equal(form.children.length, 0);
  assert.equal(button.textContent, 'Remove connection');
  form.listeners.submit({defaultPrevented:false,submitter:button});
  assert.equal(form.attributes['aria-busy'], 'true');
  assert.equal(button.attributes['aria-disabled'], 'true');
  assert.match(form.children[0].textContent, /has not been confirmed/);
  let prevented = false;
  form.listeners.submit({defaultPrevented:false,submitter:button,preventDefault() { prevented = true; }});
  assert.equal(prevented, true);
  assert.equal(form.children.length, 1);
});

test('browser back restoration clears pending controls without replaying a request', () => {
  const {form,window} = setup();
  const button = element({textContent:'Save mapping'});
  form.listeners.submit({defaultPrevented:false,submitter:button});
  window.listeners.pageshow();
  assert.equal(button.textContent, 'Save mapping');
  assert.equal(button.attributes['aria-disabled'], undefined);
  assert.equal(form.attributes['aria-busy'], undefined);
  assert.equal(form.children[0].removed, true);
  form.listeners.submit({defaultPrevented:false,submitter:button});
  assert.equal(form.children.length, 2, 'a later deliberate submit remains possible');
});

test('pages without sites or provider forms need no enhancement', () => {
  assert.doesNotThrow(() => vm.runInNewContext(source, {
    document:{querySelectorAll: () => []}, window:element(),
  }));
});
