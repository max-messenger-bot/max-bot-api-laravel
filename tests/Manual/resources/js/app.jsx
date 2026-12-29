import React from 'react';
import { createRoot } from 'react-dom/client';
import { Flex, MaxUI, Panel, Typography } from '@maxhub/max-ui';

export function mountPage(Page, { showBackButton = true } = {}) {
    const root = document.getElementById('manual-app');
    const props = JSON.parse(root.dataset.props);
    configureBackButton(showBackButton);

    createRoot(root).render(
        <MaxUI resetBody>
            <main>
                <Flex direction="column" align="stretch">
                    <PageTitle title={root.dataset.title} />
                    <div style={{ paddingBlock: 16 }}>
                        <Page {...props} />
                    </div>
                </Flex>
            </main>
        </MaxUI>,
    );
}

function PageTitle({ title }) {
    return (
        <Panel mode="secondary" centeredX style={{ position: 'sticky', top: 0, zIndex: 1 }}>
            <header>
                <Typography.Headline asChild variant="small"><h1>{title}</h1></Typography.Headline>
            </header>
        </Panel>
    );
}

function configureBackButton(enabled) {
    const app = window.WebApp;
    const backButton = app?.BackButton;
    if (!backButton) {
        return;
    }

    if (!enabled) {
        const hide = () => backButton.hide();
        hide();
        window.addEventListener('pageshow', hide);
        return;
    }

    if (!app.initData) {
        return;
    }

    const goBack = () => window.history.back();
    const show = () => {
        backButton.onClick(goBack);
        backButton.show();
    };
    const hide = () => {
        backButton.offClick(goBack);
        backButton.hide();
    };

    if (document.readyState === 'complete') {
        show();
    }
    window.addEventListener('pageshow', show);
    window.addEventListener('pagehide', hide);
}
