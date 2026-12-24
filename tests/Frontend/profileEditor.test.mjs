import { test } from 'node:test';
import assert from 'node:assert/strict';
import { editorSteps, resolveProfileType } from '../../resources/js/Pages/XrayCustomConfigs/profileEditor.js';

test('new profiles infer the internal type only from explicitly selected sources', () => {
    assert.equal(resolveProfileType({ xray_inbound_ids: [1] }), 'inbound');
    assert.equal(resolveProfileType({ proxy_ids: [1] }), 'proxy');
    assert.equal(resolveProfileType({ external_subscription_ids: [1] }), 'external_subscription');
    assert.equal(resolveProfileType({ xray_inbound_ids: [1], proxy_ids: [1] }), 'custom');
    assert.equal(resolveProfileType({ external_subscription_config_ids: [1] }), 'custom');
});

test('edits retain legacy and unchanged types, but allow a typed profile to combine sources', () => {
    const typed = { configuration_type: 'inbound', xray_inbound_ids: [1], include_in_legacy: false };
    assert.equal(resolveProfileType({ xray_inbound_ids: ['1'] }, typed, true), 'inbound');
    assert.equal(resolveProfileType({ xray_inbound_ids: [1, 2] }, typed, true), 'custom');
    const legacy = { configuration_type: 'custom', xray_inbound_ids: [1], include_in_legacy: true };
    assert.equal(resolveProfileType({ proxy_ids: [1] }, legacy, true), 'custom');
});

test('URI and preserved JSON hide routing and balancing steps, including navigation order', () => {
    const keys = (format, preserve) => editorSteps(format, preserve).map(step => step.key);
    assert.deepEqual(keys('json', false), ['basic', 'source', 'format', 'routing', 'groups', 'preview']);
    assert.deepEqual(keys('uri', false), ['basic', 'source', 'format', 'preview']);
    assert.deepEqual(keys('json', true), ['basic', 'source', 'format', 'preview']);
});
