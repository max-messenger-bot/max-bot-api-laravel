import React, { useState } from 'react';
import { Button, CellList, Flex, StatusBadge } from '@maxhub/max-ui';

import { mountPage } from '../app.jsx';

const tests = [
    ['direct', 'Прямой вызов MaxAppAuthenticator'],
    ['middleware', 'Авторизация через middleware'],
    ['formRequest', 'Авторизация через MaxAppRequest'],
    ['middlewareRequest', 'Middleware + TestMaxRequest'],
    ['middlewareMaxRequest', 'Middleware + MaxAppRequest'],
    ['defaultBot', 'MaxAppRequest с ботом по умолчанию'],
    ['phone', 'Запросить и проверить номер телефона'],
];

function Tests({ routes, csrfToken }) {
    const [running, setRunning] = useState(null);
    const [result, setResult] = useState(null);

    async function runTest(test) {
        setRunning(test);
        setResult(null);

        try {
            const webApp = window.WebApp;
            const initData = webApp?.initData;
            let contact;
            if (test === 'phone') {
                if (!initData || typeof webApp.requestContact !== 'function') {
                    setResult({ test, status: 'negative', text: 'Запрос номера доступен внутри MAX.' });
                    return;
                }

                const { phone, authDate, hash } = await webApp.requestContact();
                contact = { phone, authDate, hash };
            }

            const response = await fetch(routes[test], {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    ...(initData && { 'X-Max-App-Auth': initData }),
                    ...(contact && { 'Content-Type': 'application/json' }),
                },
                ...(contact && { body: JSON.stringify(contact) }),
            });
            const data = await response.json();
            if (!response.ok) {
                const details = [`HTTP ${response.status}`, data.code, data.message].filter(Boolean);
                setResult({ test, status: 'negative', text: details.join(' · ') });
                return;
            }

            if (test === 'phone') {
                const date = new Date(data.authDate).toLocaleString('ru-RU');
                setResult({ test, status: 'positive', text: `Телефон: ${data.phone} · Дата подписи: ${date}` });
                return;
            }

            const fields = [`ID пользователя: ${data.userId}`];
            if (data.chatId !== null) {
                fields.push(`ID чата: ${data.chatId}`);
            }
            fields.push(`Дата данных: ${new Date(data.authDate).toLocaleString('ru-RU')}`);
            setResult({ test, status: 'positive', text: fields.join(' · ') });
        } catch (error) {
            const code = error?.error?.code ?? error?.code;
            const text = code === 'client.request_phone.user_refused_provide_phone_number'
                ? 'Пользователь отказался предоставить номер телефона.'
                : 'Не удалось получить результат теста.';
            setResult({ test, status: 'negative', text });
        } finally {
            setRunning(null);
        }
    }

    return (
        <CellList mode="island">
            <Flex direction="column" align="stretch" gap={8}>
                {tests.map(([key, label]) => (
                    <div key={key}>
                        <Button type="button" size="small" stretched loading={running === key}
                            disabled={running !== null} onClick={() => runTest(key)}>
                            {label}
                        </Button>
                        <div role="status">
                            {result?.test === key && <StatusBadge status={result.status} text={result.text} />}
                        </div>
                    </div>
                ))}
            </Flex>
        </CellList>
    );
}

mountPage(Tests);
