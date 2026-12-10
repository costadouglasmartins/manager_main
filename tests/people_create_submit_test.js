// Run: node manager_main/tests/people_create_submit_test.js
// Exercise the real submit listener with controlled HTTP responses, without a browser or database.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../public/assets/js/people/create.js'), 'utf8');
const start = source.indexOf('\t\tfunction focusFirstInvalidControl()');
const end = source.indexOf('\n\t\tform.addEventListener("input", saveFormState);', start);
assert(start > 0 && end > start);

function scenario(fetchImpl) {
    const listeners = {};
    const result = { draft: 'saved draft', alerts: [], requests: 0, step: 6 };
    const field = {
        dataset: {}, message: '',
        setCustomValidity(message) { this.message = message; },
        closest() { return { dataset: { step: '2' } }; },
        focus() { result.focused = true; }
    };
    const form = {
        action: '/person/store', classList: { add() {} },
        elements: { namedItem: () => field },
        addEventListener(name, fn) { listeners[name] = fn; },
        setAttribute() {}, removeAttribute() {},
        querySelector() { return field.message ? field : null; },
        checkValidity: () => true
    };
    const context = {
        form, btnSubmit: { disabled: false }, isSubmitting: false,
        userUsername: {}, usernameUniqueConfig: {}, phoneNumberUniqueConfig: {}, emailUniqueConfig: {},
        validatePersonDocumentAvailability: async () => true,
        validateUniqueFieldAvailability: async () => true,
        validateUniqueFieldList: async () => true,
        getPhoneNumberFields: () => [], getEmailAddressFields: () => [],
        saveFormState() { result.draft = 'saved draft'; },
        clearFormState() { result.draft = null; },
        showStep(step) { result.step = step; },
        showAlert(message) { result.alerts.push(message); },
        getDefaultFieldFeedback() {}, resetFieldFeedback() {}, setFieldFeedback() {},
        FormData: class {},
        window: {
            requestAnimationFrame(fn) { fn(); },
            location: { assign(url) { result.redirect = url; } }
        },
        async fetch(url, options) {
            result.requests++;
            assert.equal(url, '/person/store');
            assert.equal(options.headers.Accept, 'application/json');
            return fetchImpl();
        }
    };
    vm.runInNewContext(source.slice(start, end), context);
    return {
        result, field, context,
        submit: () => listeners.submit({ preventDefault() {}, stopPropagation() {} }),
        edit: () => listeners.input({ target: field })
    };
}

(async () => {
    for (const response of [
        async () => ({ ok: false, json: async () => ({ message: 'Falha no servidor.' }) }),
        async () => { throw new Error('Network failed'); },
        async () => ({ ok: false, json: async () => { throw new Error('Invalid JSON'); } })
    ]) {
        const test = scenario(response);
        await test.submit();
        assert.equal(test.result.draft, 'saved draft', 'Failures must retain the draft.');
        assert.equal(test.result.redirect, undefined);
        assert.equal(test.context.btnSubmit.disabled, false, 'Retry must remain available.');
        assert.equal(test.result.alerts.length, 1);
    }

    const invalid = scenario(async () => ({ ok: false, json: async () => ({
        message: 'Usuário indisponível.', errors: { 'user[username]': 'Usuário indisponível.' }
    }) }));
    await invalid.submit();
    assert.equal(invalid.result.draft, 'saved draft');
    assert.equal(invalid.result.step, 2, 'Server validation must reveal the invalid field.');
    assert.equal(invalid.result.focused, true);
    assert.equal(invalid.field.message, 'Usuário indisponível.');
    invalid.edit();
    assert.equal(invalid.field.message, '', 'Editing must clear the server validation error.');

    let finish;
    const successful = scenario(() => new Promise(resolve => { finish = resolve; }));
    const pending = successful.submit();
    // Wait for asynchronous pre-submit validations to reach the POST.
    while (!finish) await Promise.resolve();
    await successful.submit();
    assert.equal(successful.result.requests, 1, 'Repeated clicks must issue only one POST.');
    assert.equal(successful.result.draft, 'saved draft', 'Pending requests must retain the draft.');
    finish({ ok: true, json: async () => ({ success: true, redirect: '/person' }) });
    await pending;
    assert.equal(successful.result.draft, null, 'Confirmed success must clear the draft.');
    assert.equal(successful.result.redirect, '/person');
    console.log('People create submit regression checks passed.');
})().catch(error => { console.error(error); process.exitCode = 1; });
