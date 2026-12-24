import React from 'react';
import ReactDOM from 'react-dom';
import { GraphiQL } from 'graphiql';
import 'graphiql/graphiql.css';
import { createCapsGraphqlFetcher, createMemoryStorage } from './graphql-explorer-fetcher.mjs';

const root = document.getElementById('caps-graphql-explorer');
if (root) {
    try {
        const fetcher = createCapsGraphqlFetcher({
            endpoint: root.dataset.endpoint,
            csrfToken: document.querySelector('meta[name="csrfToken"]')?.content,
            origin: window.location.origin,
            fetchImpl: window.fetch.bind(window),
        });
        ReactDOM.render(
            <GraphiQL
                fetcher={fetcher}
                defaultQuery={'# Esegui la query o apri Docs per esplorare le API.\n{\n  apiVersion\n}'}
                storage={createMemoryStorage()}
                isHeadersEditorEnabled={false}
                shouldPersistHeaders={false}
                showPersistHeadersSettings={false}
            />,
            root
        );
    } catch (error) {
        root.textContent = 'Impossibile inizializzare GraphQL Explorer: ' + error.message;
    }
}
