const { build } = require('esbuild');

const common = {
  entryPoints: [`${__dirname}/index.js`], bundle: true, minify: true, target: 'es2020', legalComments: 'none',
  plugins: [{ name: 'websocket-only', setup: (b) => b.onResolve({ filter: /^socket\.io-client$/ }, () => ({ path: `${__dirname}/socket.js` })) }],
};

Promise.all([
  build({ ...common, format: 'iife', globalName: 'Realtime', outfile: `${__dirname}/../dist/realtime.js` }), // script tag
  build({ ...common, format: 'esm', outfile: `${__dirname}/../dist/realtime.mjs` }), // Vite, React, Vue
]).catch(() => process.exit(1));
