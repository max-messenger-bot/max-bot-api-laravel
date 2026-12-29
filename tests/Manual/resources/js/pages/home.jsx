import React from 'react';
import { CellHeader, CellList, CellSimple, Flex } from '@maxhub/max-ui';

import { mountPage } from '../app.jsx';

function Home({ messagesUrl, testsUrl }) {
    const app = window.WebApp;
    const isInMax = Boolean(app?.initData);
    const payload = app?.initDataUnsafe?.start_param;
    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

    return (
        <Flex direction="column" align="stretch" gap={16}>
            <section aria-labelledby="runtime-title">
                <CellList
                    mode="island"
                    filled={true}
                    header={<CellHeader id="runtime-title" role="heading" aria-level={2}>Среда запуска</CellHeader>}
                >
                    <CellSimple height="compact" title="Открыто" after={isInMax ? 'В MAX' : 'В браузере'} />
                    {isInMax && app.platform && <CellSimple height="compact" title="Платформа" after={app.platform} />}
                    {isInMax && app.version && <CellSimple height="compact" title="Версия MAX" after={app.version} />}
                    {typeof payload === 'string' && payload !== '' && (
                        <CellSimple height="compact" overline="Payload" title={payload} />
                    )}
                    <CellSimple height="compact" title="Тема WebView" after={prefersDark ? 'Тёмная' : 'Светлая'} />
                </CellList>
            </section>
            <nav aria-labelledby="sections-title">
                <CellList
                    mode="island"
                    filled={true}
                    header={<CellHeader id="sections-title" role="heading" aria-level={2}>Разделы</CellHeader>}
                >
                    <CellSimple asChild surface="island" title="Отправка сообщения" showChevron>
                        <a href={messagesUrl} />
                    </CellSimple>
                    <CellSimple asChild surface="island" title="Тесты" showChevron>
                        <a href={testsUrl} />
                    </CellSimple>
                </CellList>
            </nav>
        </Flex>
    );
}

mountPage(Home, { showBackButton: false });
