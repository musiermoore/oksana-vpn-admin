export const submitEmbeddedSource = async (form, url, emit, submitError) => {
    if (form.processing) return;

    form.processing = true;
    form.clearErrors();
    submitError.value = '';
    emit('busy', true);

    try {
        const response = await window.axios.post(url, form.data(), {
            headers: { Accept: 'application/json' },
        });
        if (!Number.isInteger(response.data?.id) || response.data.id <= 0) {
            throw new Error('Missing created source ID');
        }
        emit('created', response.data);
    } catch (error) {
        const response = error.response;
        if (response?.status === 422 && response.data?.errors) {
            form.setError(Object.fromEntries(
                Object.entries(response.data.errors).map(([field, messages]) => [
                    field, Array.isArray(messages) ? messages[0] : String(messages),
                ]),
            ));
        } else {
            submitError.value = 'Не удалось сохранить источник. Проверьте список источников перед повторной попыткой.';
        }
    } finally {
        form.processing = false;
        emit('busy', false);
    }
};
