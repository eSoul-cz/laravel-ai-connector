// The shared prop `aiConnector` is the entry for a person who may open the page and null for everybody else.
...(page.props.aiConnector
    ? [
          {
              id: 'ai-connector',
              label: (page.props.aiConnector as { label: string }).label,
              run: () => router.visit((page.props.aiConnector as { url: string }).url),
          },
      ]
    : []),
