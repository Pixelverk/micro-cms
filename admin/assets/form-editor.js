// ----------------------------
// Form editor
// ----------------------------

const formFields = document.getElementById('form-fields');
const formFieldTemplate = document.getElementById('form-field-template');
const addFormField = document.getElementById('add-form-field');

const formEditorText = (key, fallback) => window.adminTranslations?.[key] || fallback;

if (formFields && formFieldTemplate) {
    const fieldNumber = (index) => formEditorText('forms_manage_field_number', 'Field :number')
        .replace(':number', String(index));

    const nextFieldIndex = () => {
        let highest = -1;

        formFields.querySelectorAll('[name^="fields["]').forEach(input => {
            const match = /^fields\[(\d+)\]/.exec(input.name);

            if (match) {
                highest = Math.max(highest, Number.parseInt(match[1], 10));
            }
        });

        return highest + 1;
    };

    const renumberFields = () => {
        formFields.querySelectorAll(':scope > .form-field').forEach((row, index) => {
            const legend = row.querySelector(':scope > legend');

            if (legend) {
                legend.textContent = fieldNumber(index + 1);
            }
        });
    };

    const toggleFieldOptions = (row) => {
        const type = row.querySelector('[data-field-type]')?.value || 'text';
        const enabled = type === 'select' || type === 'radio';

        row.querySelectorAll('[data-options-field]').forEach(wrapper => {
            const textarea = wrapper.querySelector('textarea');

            if (!textarea) {
                return;
            }

            wrapper.hidden = !enabled;
            textarea.disabled = !enabled;

            if (!enabled) {
                textarea.required = false;
                delete textarea.dataset.languageRequired;
                return;
            }

            if (!wrapper.hasAttribute('data-options-base')) {
                textarea.required = false;
                return;
            }

            const panel = wrapper.closest('[data-language-panel]');

            if (panel && panel.hidden) {
                textarea.required = false;
                textarea.dataset.languageRequired = '1';
            } else {
                textarea.required = true;
                delete textarea.dataset.languageRequired;
            }
        });
    };

    const addField = () => {
        const index = nextFieldIndex();
        const holder = document.createElement('div');

        holder.innerHTML = formFieldTemplate.innerHTML.replace(/__INDEX__/g, String(index)).trim();

        const row = holder.firstElementChild;

        if (!row) {
            return;
        }

        formFields.appendChild(row);
        window.cmsRefreshLanguageTabs?.();
        toggleFieldOptions(row);
        renumberFields();

        const label = Array.from(row.querySelectorAll('[data-field-label]')).find(input => {
            const panel = input.closest('[data-language-panel]');

            return !panel || !panel.hidden;
        });

        label?.focus();
    };

    if (addFormField) {
        addFormField.addEventListener('click', addField);
    }

    formFields.addEventListener('click', (event) => {
        const button = event.target.closest('button');

        if (!button) {
            return;
        }

        const row = button.closest('.form-field');

        if (!row) {
            return;
        }

        if (button.classList.contains('remove-btn')) {
            row.remove();
            renumberFields();
            return;
        }

        if (button.classList.contains('move-up')) {
            const previous = row.previousElementSibling;

            if (previous && previous.classList.contains('form-field')) {
                formFields.insertBefore(row, previous);
                renumberFields();
            }

            return;
        }

        if (button.classList.contains('move-down')) {
            const next = row.nextElementSibling;

            if (next && next.classList.contains('form-field')) {
                formFields.insertBefore(row, next.nextElementSibling);
                renumberFields();
            }
        }
    });

    formFields.addEventListener('change', (event) => {
        if (event.target.matches('[data-field-type]')) {
            const row = event.target.closest('.form-field');

            if (row) {
                toggleFieldOptions(row);
            }
        }
    });

    formFields.querySelectorAll(':scope > .form-field').forEach(toggleFieldOptions);
    renumberFields();
}

// A new form's key follows its label until someone edits the key themselves.
const formLabel = document.getElementById('form-label');
const formSlug = document.getElementById('form-slug');

if (formLabel && formSlug && formSlug.dataset.auto === '1') {
    let slugTouched = false;

    formSlug.addEventListener('input', () => {
        slugTouched = true;
    });

    formLabel.addEventListener('input', () => {
        if (slugTouched) {
            return;
        }

        formSlug.value = formLabel.value
            .normalize('NFKD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/-+/g, '-')
            .replace(/^-+|-+$/g, '');
    });
}
