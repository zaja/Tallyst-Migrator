import app from 'flarum/admin/app';

app.initializers.add('tallyst-xf-redirect', () => {
  app.registry
    .for('tallyst-xf-redirect')
    .registerSetting({
      setting: 'tallyst-xf-redirect.domains',
      type: 'textarea',
      label: 'Old forum addresses (one per line)',
      help:
        'Leave empty if the forum kept its address. Otherwise list every old address, ' +
        'for example “old-forum.com” or “old-forum.com/community”. The old domain must ' +
        'still point to this server.',
    })
    .registerSetting({
      setting: 'tallyst-xf-redirect.fallback',
      type: 'select',
      label: 'When the old content no longer exists',
      help: '“410 Gone” tells search engines to drop the page and is best for SEO.',
      default: 'gone',
      options: {
        gone: 'Show “410 Gone” (recommended)',
        home: 'Send the visitor to the home page',
        search: 'Send the visitor to search',
      },
    })
    .registerSetting({
      setting: 'tallyst-xf-redirect.canonicalHost',
      type: 'switch',
      label: 'Send every visit on an old domain to the new one',
      help: 'Turn on only if the forum moved to a new domain.',
    });
});
