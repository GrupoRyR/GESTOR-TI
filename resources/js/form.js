// Create/edit app form. Loaded by header.js only on the pages that have the "Agregar persona" input, as a separate chunk.
//
// Enter in a form field saves the form: the first submit button of the form is the (hidden) save one, so Enter works
// from every field without JavaScript. In the "Agregar persona" input that would save the whole app when the person
// meant to add somebody, so here Enter clicks that fold's own button instead: the same POST to the catalog route that
// the button makes (the typed values are kept and the new person comes back chosen). Without this script Enter still
// saves the app, and the hint under the input says so.
//
// setUpForm() takes the document so tests/js/form.test.mjs can run it on a fake DOM. One delegated listener, so it
// finds the input whatever the page does with the markup.

const NEW_PERSON = '[name="new_person"]';
const ADD_BUTTON = 'button[name="return_to"]';

export function setUpForm(doc) {
    doc.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || event.isComposing) return;
        // A modified Enter (Ctrl/Cmd+Enter, Shift+Enter) keeps whatever the browser does with it.
        if (event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;

        const input = event.target;
        if (!input?.matches?.(NEW_PERSON)) return;

        const button = input.closest('details')?.querySelector(ADD_BUTTON);
        if (!button) return;

        event.preventDefault();
        button.click();
    });
}
