'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');
const { retired, count } = require('./_retired_words');

const rules = retired();

function articleWordErrors(articles) {
  const errors = [];
  for (const article of articles) {
    if (article.app !== 'milepost') continue;
    const body = article.body.format === 'text' ? article.body.text
      : article.body.blocks.flatMap((block) => block.type === 'steps' ? block.items : [block.text]).join('\n');
    for (const [field, text] of Object.entries({ title: article.title, summary: article.summary, body })) {
      for (const word of Object.keys(count(text, rules))) {
        errors.push(`${article.id} (${field}): "${word}"`);
      }
    }
  }
  return errors;
}

test('Milepost guide titles, summaries and bodies use the glossary', () => {
  const articles = ['staff', 'customer'].flatMap((index) => {
    const file = path.join(REPO_ROOT, 'portal/resources/help', index, index + '-index.json');
    return JSON.parse(fs.readFileSync(file, 'utf8')).articles;
  });
  assert.deepEqual(articleWordErrors(articles), []);
});

test('the guide guard catches retired words in prose and steps, respecting keep-phrases, case and app', () => {
  const article = { id: 'mp-example', app: 'milepost', title: 'Protection', summary: 'Check a computer.',
    body: { format: 'blocks', blocks: [
      { type: 'paragraph', text: 'Choose **Endpoint protection**.' },
      { type: 'steps', items: ['Read the noc note.', 'Look for the machines.'] },
    ] } };
  assert.deepEqual(articleWordErrors([article]), ['mp-example (body): "machine"']);
  const kept = { ...article, body: { format: 'text', text: 'Open **Endpoint protection** in the Technician Workspace.' } };
  assert.deepEqual(articleWordErrors([kept, { ...article, app: 'safeharbor' }]), []);
  assert.deepEqual(articleWordErrors([{ ...kept, title: 'Machines', summary: 'Open the NOC.',
    body: { format: 'text', text: 'Check for patches.' } }]), [
    'mp-example (title): "machine"', 'mp-example (summary): "NOC"', 'mp-example (body): "patch"',
  ]);
});
