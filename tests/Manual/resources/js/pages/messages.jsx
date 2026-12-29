import React, { useState } from 'react';
import {
    Button, CellHeader, CellList, CellSimple, Container, Input, Segmented, Select, StatusBadge, Switch, Textarea,
    Typography,
} from '@maxhub/max-ui';

import { mountPage } from '../app.jsx';

const formats = [
    { id: 'plain', title: 'Текст' },
    { id: 'markdown', title: 'Markdown' },
    { id: 'html', title: 'HTML' },
];

const attachments = [
    { value: 'none', label: 'Без файла' },
    { value: 'chunked', label: 'MaxUploader' },
    { value: 'multipart', label: 'MaxMultipartFormUploader' },
];

function Field({ name, label, hint, error, children }) {
    const labelId = `${name}-label`;
    const hintId = hint ? `${name}-hint` : undefined;
    const errorId = error ? `${name}-error` : undefined;

    return (
        <div>
            <CellHeader fullWidth titleStyle="normal">
                <label htmlFor={name} id={labelId}>{label}</label>
            </CellHeader>
            {children({
                id: name,
                name,
                'aria-labelledby': labelId,
                'aria-invalid': error ? true : undefined,
                'aria-describedby': [hintId, errorId].filter(Boolean).join(' ') || undefined,
            })}
            {hint && <Typography.Text id={hintId} variant="note">{hint}</Typography.Text>}
            {error && <Typography.Text id={errorId} role="alert">{error}</Typography.Text>}
        </div>
    );
}

function SelectField({ name, label, options, value, error, optional = false }) {
    const initialValue = options.find(option => option.value === String(value))?.value;

    return (
        <Field name={name} label={label} error={error}>
            {control => (
                <Select
                    {...control}
                    options={options}
                    defaultValue={initialValue}
                    placeholder={optional ? 'Без добавления кнопки' : 'Выберите из списка'}
                    withClearButton={optional}
                    aria-required={!optional}
                />
            )}
        </Field>
    );
}

function Messages({ action, csrfToken, status, errors, options, values }) {
    const error = name => errors[name]?.[0];
    const formatError = error('format');
    const [format, setFormat] = useState(() => formats.find(option => option.id === values.format)?.id ?? 'plain');

    return (
        <form action={action} method="post">
            <input type="hidden" name="_token" value={csrfToken} />
            {status && <div role="status"><StatusBadge status="positive" text={status} /></div>}
            {error('send') && <Typography.Text role="alert">{error('send')}</Typography.Text>}
            <CellList mode="island" filled={true}>
                <SelectField
                    name="recipient_id"
                    label="Получатель"
                    options={options.recipient_id}
                    value={values.recipient_id}
                    error={error('recipient_id')}
                />
                <SelectField
                    name="bot_id"
                    label="Отправитель"
                    options={options.bot_id}
                    value={values.bot_id}
                    error={error('bot_id')}
                />
                <Field
                    name="text"
                    label="Текст сообщения"
                    hint="До 4000 символов"
                    error={error('text')}
                >
                    {control => (
                        <Textarea
                            {...control}
                            mode="secondary"
                            rows={7}
                            required
                            defaultValue={typeof values.text === 'string' ? values.text : ''}
                        />
                    )}
                </Field>
                <CellHeader id="format-label" fullWidth titleStyle="normal">Формат сообщения</CellHeader>
                <Container asChild>
                    <div role="group" aria-labelledby="format-label"
                        aria-describedby={formatError ? 'format-error' : undefined}>
                        <Segmented items={formats} activeItem={format} onClick={setFormat} />
                        <input type="hidden" name="format" value={format} />
                    </div>
                </Container>
                {formatError && <Typography.Text id="format-error" role="alert">{formatError}</Typography.Text>}
                <SelectField
                    name="attachment"
                    label="Прикрепить README.md"
                    options={attachments}
                    value={values.attachment}
                    error={error('attachment')}
                />
                <SelectField
                    name="mini_app_bot_id"
                    label="Кнопка MiniApp"
                    options={options.mini_app_bot_id}
                    value={values.mini_app_bot_id}
                    error={error('mini_app_bot_id')}
                    optional
                />
                <Field
                    name="mini_app_payload"
                    label="Payload"
                    hint="Необязательно. До 512 символов. Допустимы латинские буквы, цифры, дефис и подчёркивание."
                    error={error('mini_app_payload')}
                >
                    {control => (
                        <Input
                            {...control}
                            maxLength={512}
                            defaultValue={typeof values.mini_app_payload === 'string' ? values.mini_app_payload : ''}
                        />
                    )}
                </Field>
                <CellSimple
                    title={<label htmlFor="add_mini_app_link">Добавить ссылку</label>}
                    after={
                        <Switch
                            id="add_mini_app_link"
                            name="add_mini_app_link"
                            value="1"
                            defaultChecked={values.add_mini_app_link}
                            aria-invalid={error('add_mini_app_link') ? true : undefined}
                            aria-describedby={error('add_mini_app_link') ? 'add_mini_app_link-error' : undefined}
                        />
                    }
                />
                {error('add_mini_app_link') && (
                    <Typography.Text id="add_mini_app_link-error" role="alert">
                        {error('add_mini_app_link')}
                    </Typography.Text>
                )}
            </CellList>
            <CellList mode="island">
                <Button type="submit" stretched>Отправить</Button>
            </CellList>
        </form>
    );
}

mountPage(Messages);
