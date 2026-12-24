// npm test, or for another version: PHP=php7.4 npm test
const { test, after } = require('node:test');
const assert = require('node:assert');
const net = require('net');
const { spawn, execFileSync } = require('child_process');
const { createHmac, randomUUID } = require('crypto');
const { io } = require('socket.io-client');
const WebSocket = require('ws');

const PHP = process.env.PHP || 'php';
const SECRET = 's'.repeat(40);
const sockets = [];
const servers = [];
let errors = '';
after(() => {
  sockets.forEach((socket) => socket.close());
  servers.forEach((server) => server.kill());
});

const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });
const until = async (check, ms = 5000) => {
  for (const end = Date.now() + ms; Date.now() < end; await wait(20)) if (await check()) return true;
  return false;
};
const freePort = () => new Promise((resolve) => {
  const server = net.createServer().listen(0, '127.0.0.1', () => { const { port } = server.address(); server.close(() => resolve(port)); });
});
const encode = (bytes) => Buffer.from(bytes).toString('base64url');
function token(claims, secret = SECRET) {
  const body = encode(JSON.stringify({ jti: randomUUID(), contacts: null, iat: Date.now(), exp: Date.now() + 60000, ...claims }));
  return `${body}.${encode(createHmac('sha256', secret).update(`sait-rtc:token:${body}`).digest())}`;
}

async function start(options) {
  const port = await freePort();
  const config = JSON.stringify({ secret: SECRET, port, ...options });
  const server = spawn(PHP, [`${__dirname}/server.php`, config]);
  servers.push(server);
  server.stderr.on('data', (text) => { errors += text; });
  const url = `http://127.0.0.1:${port}`;
  assert.ok(await until(() => fetch(url).then(() => true, () => false)), `server did not start: ${errors}`);
  // Gives a connected socket, or null when refused
  const connect = (feature, name, extra, claims) => new Promise((resolve) => {
    const socket = io(`${url}/${feature}`, {
      path: '/realtime', transports: ['websocket'], reconnection: false, forceNew: true,
      auth: name ? { token: token({ id: name, name, ...claims }) } : {}, ...extra,
    });
    sockets.push(socket);
    socket.once('connect', () => resolve(socket));
    socket.once('connect_error', (err) => { socket.why = err.message; resolve(null); });
  });
  const website = (method, ...args) => JSON.parse(execFileSync(PHP, [`${__dirname}/website.php`, config, method, JSON.stringify(args)]));
  return { server, port, url, connect, website };
}

const ask = (socket, ...args) => socket.timeout(3000).emitWithAck(...args);

test('only a valid token can log in', async () => {
  const { connect, website } = await start();
  const now = Date.now();
  const good = token({ id: '1', name: 'Ann' });
  const [body, signature] = good.split('.');
  const bad = [
    undefined, null, 5, {}, [], '', '.', 'a.b', good + 'x', `${body}.`, `.${signature}`, body,
    `${encode('{"id":"2","name":"x","contacts":null,"iat":1,"exp":99999999999999}')}.${signature}`,
    token({ id: '1', name: 'Ann' }, 'x'.repeat(40)), token({ id: '1', name: 'Ann', iat: now - 9000, exp: now - 1 }),
  ];
  for (const value of bad) assert.equal(await connect('chat', null, { auth: { token: value } }), null, JSON.stringify(value));
  const real = await connect('chat', null, { auth: { token: website('token', 7, 'Zoë <b>', ['8']) } });
  assert.ok(real, 'a token made by PHP works');
  assert.equal(await connect('unknown', 'ann'), null);
});

test('origins limits which websites can connect', async () => {
  const { connect } = await start({ origins: ['https://my.site'] });
  const from = (Origin) => connect('chat', 'ann', { extraHeaders: { Origin } });
  assert.ok(await from('https://my.site'));
  for (const origin of ['https://evil.example', 'http://my.site', 'https://my.site.evil.example', 'null']) assert.equal(await from(origin), null, origin);

  // Without the setting: the host of "url", or everyone when that is this computer
  for (const [url, good, wrong] of [
    ['https://my.site', ['https://my.site', 'https://my.site:8443'], ['https://evil.example', 'http://my.site', 'https://www.my.site', 'https://my.site.evil.example', 'null']],
    ['http://localhost:6001', ['http://my-app.test', 'http://127.0.0.1:8000'], []],
  ]) {
    const other = await start({ url });
    for (const Origin of good) assert.ok(await other.connect('chat', 'ann', { extraHeaders: { Origin } }), Origin);
    for (const Origin of wrong) assert.equal(await other.connect('chat', 'ann', { extraHeaders: { Origin } }), null, Origin);
  }
  assert.match(errors, /refused a connection from "https:\/\/evil.example"/);
  errors = errors.replace(/sait\/rtc: refused a connection.*\n/g, '');
});

test('calls: ring, answer, signals, hang up, meetings', async () => {
  const { connect } = await start({ ring_timeout: 1, max_participants: 2 });
  const [ann, bob, bobTab, eve] = await Promise.all([connect('video', '1'), connect('video', '2'), connect('video', '2'), connect('video', '3')]);
  const ended = [];
  bobTab.on('ended', ({ reason }) => ended.push(reason));
  const incoming = new Promise((resolve) => { bob.once('incoming', resolve); });
  const { state } = await ask(ann, 'call', ['2']);
  assert.deepEqual(state.ringing, [{ id: '2', name: '2' }]);
  assert.deepEqual((await incoming).from, { id: '1', name: '1' });
  assert.equal((await ask(eve, 'call', ['1'])).error, 'busy');
  assert.ok((await ask(eve, 'accept', state.callId)).error);
  assert.ok((await ask(eve, 'invite', state.callId, ['3'])).error);
  const answer = await ask(bob, 'accept', state.callId);
  assert.deepEqual(answer.state.members.map(({ id }) => id).sort(), [ann.id, bob.id].sort());
  assert.equal((await ask(ann, 'invite', state.callId, ['3'])).failed[0].reason, 'full');

  const signals = [];
  ann.on('signal', ({ data }) => signals.push(data));
  const signal = (from, data) => from.emit('signal', { callId: state.callId, to: ann.id, data });
  signal(eve, { media: {} });
  signal(bob, { media: { audio: true }, extra: 1 });
  signal(bob, { description: { type: 'offer', sdp: 'x'.repeat(200000) } });
  signal(bob, { candidate: { candidate: { a: 1 } } });
  signal(bob, { candidate: { candidate: 'c', sdpMid: '0', sdpMLineIndex: 0 } });
  signal(bob, { description: { type: 'offer', sdp: 'v=0' } });
  await wait(300);
  assert.deepEqual(signals, [
    { media: { audio: true, video: false, screen: false, recording: false } },
    { candidate: { candidate: 'c', sdpMid: '0', sdpMLineIndex: 0, usernameFragment: null } },
    { description: { type: 'offer', sdp: 'v=0' } },
  ]);
  const over = new Promise((resolve) => { ann.once('ended', resolve); });
  bob.emit('leave', state.callId);
  assert.equal((await over).reason, 'hangup');
  assert.deepEqual(ended, ['answered-elsewhere']);

  const late = new Promise((resolve) => { ann.once('ended', resolve); });
  assert.ok((await ask(ann, 'call', ['3'])).state);
  assert.equal((await late).reason, 'no-answer');

  const meeting = (await ask(ann, 'create-meeting')).state;
  assert.match(meeting.code, /^[a-z]{3}-[a-z]{4}-[a-z]{3}$/);
  assert.equal((await ask(bob, 'join-meeting', 'aaa-aaaa-aaa')).error, 'no-meeting');
  assert.ok((await ask(bob, 'join-meeting', meeting.code)).state);
  assert.equal((await ask(eve, 'join-meeting', meeting.code)).error, 'full');
  const left = new Promise((resolve) => { ann.once('left', resolve); });
  bob.close();
  assert.equal((await left).reason, 'disconnected');
});

test('chat: messages and files arrive, only for the right person', async () => {
  const { connect } = await start();
  const [ann, bob, bobTab, eve] = await Promise.all([connect('chat', '1'), connect('chat', '2'), connect('chat', '2'), connect('chat', '3')]);
  let leaked = 0;
  eve.onAny((event) => { if (event !== 'users') leaked += 1; });
  const got = new Promise((resolve) => { bob.once('message', resolve); });
  const text = 'Hi 😀 আলিহা </script>';
  const { message } = await ask(ann, 'message', '2', text);
  assert.deepEqual(await got, message);
  assert.equal(message.text, text);
  for (const [value, error] of [['', 'empty'], [' \n\u00a0', 'empty'], [5, 'empty'], ['x'.repeat(5001), 'too-long']]) {
    assert.equal((await ask(ann, 'message', '2', value)).error, error);
  }
  for (const to of ['1', '99', 2, null, ['2']]) assert.equal((await ask(ann, 'message', to, 'x')).error, 'offline');

  const pieces = [];
  bob.on('file-chunk', (id, piece, done) => { pieces.push(piece); done(); });
  bobTab.on('file-chunk', (id, piece, done) => done());
  const bytes = Buffer.from(Array.from({ length: 600000 }, (_, i) => i % 256));
  const file = (await ask(ann, 'file-start', { to: '2', name: '../a\u202Egpj.exe', type: 'x', size: bytes.length })).message;
  assert.equal(file.file.name, '.._agpj.exe');
  assert.ok((await ask(eve, 'file-chunk', file.id, Buffer.from('x'))).error);
  for (let i = 0; i < bytes.length; i += 262144) assert.ok((await ask(ann, 'file-chunk', file.id, bytes.subarray(i, i + 262144))).ok);
  assert.ok(Buffer.concat(pieces).equals(bytes), 'the file is the same');
  const second = (await ask(ann, 'file-start', { to: '2', name: 'a', type: '', size: 4 })).message;
  assert.ok((await ask(ann, 'file-chunk', second.id, Buffer.alloc(9))).error);
  assert.equal((await ask(ann, 'file-start', { to: '2', name: 'a', type: '', size: 1e9 })).error, 'too-large');
  assert.equal(leaked, 0);
});

test('contacts: both people need each other, and the website can change them', async () => {
  const { connect, website } = await start();
  const withList = (feature, name, contacts) => connect(feature, name, {}, { contacts });
  const [ann, bob, cat, annVideo] = await Promise.all([
    withList('chat', '1', ['2', '3']), withList('chat', '2', ['1']), withList('chat', '3', []), withList('video', '1', ['2', '3']),
  ]);
  await Promise.all([withList('video', '2', ['1']), withList('video', '3', [])]);
  let seen;
  ann.on('users', (users) => { seen = users.map(({ id }) => id).join(); });
  assert.ok((await ask(ann, 'message', '2', 'x')).message);
  assert.ok((await ask(bob, 'message', '1', 'x')).message);
  assert.equal((await ask(ann, 'message', '3', 'x')).error, 'offline');
  assert.equal((await ask(cat, 'message', '1', 'x')).error, 'offline');
  assert.equal((await ask(annVideo, 'call', ['3'])).error, 'unavailable');
  const old = token({ id: '2', name: '2', contacts: ['1'] });
  assert.equal(website('setContacts', 2, []), true);
  assert.ok(await until(() => seen === ''));
  assert.equal((await ask(ann, 'message', '2', 'x')).error, 'offline');
  const again = await connect('chat', null, { auth: { token: old } });
  assert.equal((await ask(again, 'message', '1', 'x')).error, 'offline', 'an old token does not bring old contacts back');
});

test('one_way_contacts: only the list of the sender counts', async () => {
  const { connect } = await start({ one_way_contacts: true });
  const doctor = await connect('video', 'doctor', {}, { contacts: ['patient'] });
  const patient = await connect('video', 'patient', {}, { contacts: [] });
  assert.equal((await ask(patient, 'call', ['doctor'])).error, 'unavailable');
  assert.ok((await ask(doctor, 'call', ['patient'])).state);
});

test('the website can notify and disconnect, nobody else can', async () => {
  const { connect, website, url } = await start();
  const ann = await connect('chat', '1');
  const got = new Promise((resolve) => { ann.once('notification', resolve); });
  assert.equal(website('notify', 1, { text: 'নতুন', n: 1 }), true);
  assert.deepEqual(await got, { text: 'নতুন', n: 1 });

  const body = '{"action":"disconnect","user":"1"}';
  const sign = (head, secret = SECRET, use = 'api') => `${head}.${encode(createHmac('sha256', secret).update(`sait-rtc:${use}:${head}.${body}`).digest())}`;
  const post = (signature, data = body) => fetch(`${url}/rtc-api`, { method: 'POST', body: data, headers: { 'X-Rtc-Signature': signature } }).then((r) => r.status);
  for (const signature of ['', 'a.b.c', sign(`${Date.now()}.a`, 'x'.repeat(40)), sign(`${Date.now()}.a`, SECRET, 'token'), sign(`${Date.now() - 200000}.a`)]) {
    assert.equal(await post(signature), 403, signature);
  }
  assert.equal(await post(sign(`${Date.now()}.b`), body.replace('1', '2')), 403);
  assert.equal(ann.connected, true);

  const old = token({ id: '1', name: '1' });
  const signature = sign(`${Date.now()}.c`);
  assert.equal(await post(signature), 204);
  assert.ok(await until(() => !ann.connected));
  assert.equal(await connect('chat', null, { auth: { token: old } }), null, 'a token from before the logout is refused');
  await wait(5);
  assert.ok(await connect('chat', '1'), 'a new login works');
  assert.equal(await post(signature), 403, 'the same request does not work twice');
});

test('a token works once, also when the clock of the website is different', async () => {
  const { connect, url, website } = await start();
  const once = { auth: { token: website('token', 1, 'Ann') } };
  assert.ok(await connect('chat', null, once));
  assert.equal(await connect('chat', null, once), null);

  for (const ahead of [60000, -60000]) {
    const now = () => Date.now() + ahead;
    const login = () => token({ id: '5', name: 'x', iat: now(), exp: now() + 120000 });
    const old = login();
    const body = '{"action":"disconnect","user":"5"}';
    const head = `${now()}.1e5`;
    const signature = `${head}.${encode(createHmac('sha256', SECRET).update(`sait-rtc:api:${head}.${body}`).digest())}`;
    assert.equal((await fetch(`${url}/rtc-api`, { method: 'POST', body, headers: { 'X-Rtc-Signature': signature } })).status, 204);
    assert.equal(await connect('chat', null, { auth: { token: old } }), null, `old token, ${ahead}`);
    await wait(5);
    assert.ok(await connect('chat', null, { auth: { token: login() } }), `new token, ${ahead}`);
  }
});

test('people without a login cannot block the others', async () => {
  const { connect, port, url } = await start();
  const open = (ip) => new Promise((resolve) => {
    const ws = new WebSocket(`ws://127.0.0.1:${port}/realtime/?EIO=4&transport=websocket`, { headers: { 'X-Forwarded-For': `9.9.9.9, ${ip}` } });
    sockets.push(ws);
    ws.on('error', () => resolve(null));
    ws.on('open', () => resolve(ws));
  });
  const guesser = await open('1.1.1.1');
  for (let i = 0; i < 50; i += 1) guesser.send('40/chat,{"token":"bad"}');
  assert.ok(await until(() => guesser.readyState === WebSocket.CLOSED), 'closed after some wrong logins');

  const many = await Promise.all(Array.from({ length: 130 }, () => open('2.2.2.2')));
  assert.equal(many.filter(Boolean).length, 100);
  assert.ok(await open('3.3.3.3'), 'another address can connect');

  // Requests that never end
  for (const path of ['/realtime/api', '/rtc-api', '/realtime/client.js']) {
    for (let i = 0; i < 110; i += 1) {
      const raw = net.connect(port, '127.0.0.1');
      raw.on('error', () => {});
      sockets.push({ close: () => raw.destroy() });
      raw.write(`POST ${path} HTTP/1.1\r\nHost: a\r\nContent-Length: 1000\r\n\r\nx`);
    }
  }
  await wait(300);
  assert.ok(await connect('chat', 'ann'), 'a user can still connect');
  assert.equal((await fetch(`${url}/realtime/api`, { method: 'POST', body: '{}' })).status, 404, 'the proxy never shows the API');
});

test('a browser that does not read cannot fill the memory', async () => {
  const { connect, port, server } = await start({ rate_limit: false });
  const files = () => require('fs').readdirSync(`/proc/${server.pid}/fd`).length;
  const ann = await connect('chat', 'ann');
  const before = files();
  const slow = await Promise.all(Array.from({ length: 6 }, () => new Promise((resolve) => {
    const ws = new WebSocket(`ws://127.0.0.1:${port}/realtime/?EIO=4&transport=websocket`);
    ws.on('open', () => ws.send(`40/chat,${JSON.stringify({ token: token({ id: 'slow', name: 'slow' }) })}`));
    ws.on('message', (data) => { if (String(data).startsWith('40/chat')) { ws._socket.pause(); resolve(ws); } });
    ws.on('error', () => {});
  })));
  const memory = () => Number(/VmRSS:\s+(\d+)/.exec(require('fs').readFileSync(`/proc/${server.pid}/status`))[1]) / 1024;
  const atStart = memory();
  let most = 0;
  let sent = 0;
  for (; sent < 4000; sent += 100) {
    const answers = await Promise.all(Array.from({ length: 100 }, () => ask(ann, 'message', 'slow', '\u0986'.repeat(5000))));
    most = Math.max(most, memory());
    if (answers.some(({ error }) => error === 'offline')) break;
  }
  assert.ok(sent < 4000, 'the slow user is disconnected');
  assert.ok(most - atStart < 60, `memory grew ${Math.round(most - atStart)} MB`);
  assert.ok(await until(() => files() <= before, 9000), `still open: ${files() - before}`);
  slow.forEach((ws) => ws.terminate());
});

test('broken data does not stop the server', async () => {
  const { connect, server, port } = await start({ rate_limit: false });
  const junk = [null, 1, 1.5, 'x', '', {}, [], [[]], { a: 1 }, [{ a: 1 }], { callId: [], to: {}, data: 1 }, { to: '1', name: {}, type: [], size: 5 }, Buffer.from('x')];
  const events = {
    video: ['ice-servers', 'call', 'invite', 'accept', 'create-meeting', 'join-meeting', 'signal', 'leave', 'toString', ''],
    chat: ['message', 'typing', 'file-start', 'file-cancel'],
  };
  await connect('chat', '1');
  for (const [feature, names] of Object.entries(events)) {
    const eve = await connect(feature, 'eve');
    let answers = 0;
    let asked = 0;
    for (const name of names) {
      for (const a of junk) {
        for (const b of junk) {
          if (Buffer.isBuffer(a) && Buffer.isBuffer(b)) continue; // two parts of bytes close the connection
          eve.emit(name, a, b);
          asked += 1;
          eve.emit(name, a, b, () => { answers += 1; });
        }
      }
    }
    await wait(500);
    assert.equal(eve.connected, true, feature);
    assert.ok(answers >= asked / 2, // typing and file-cancel have no answer
      `${answers} of ${asked} answers`);
  }
  // Packets that a browser never sends
  const packets = ['', '4', '9', '40', '40/chat,', '40/chat,5', '42/chat,', '42/chat,{}', '42/chat,[]', '42/chat,[1]', '42["x"]', '43/chat,999999999999999[]', '43/chat,[]',
    '451-/chat,["file-chunk",{"_placeholder":true}]', '4599-/chat,[]', '42/chat,["a"', `42/chat,${'['.repeat(500)}`, '4\u0000', '46', '1', '5', 'x'.repeat(400000)];
  for (const packet of packets) {
    const ws = new WebSocket(`ws://127.0.0.1:${port}/realtime/?EIO=4&transport=websocket`);
    ws.on('error', () => {});
    await new Promise((resolve) => { ws.on('open', resolve); });
    ws.send(`40/chat,${JSON.stringify({ token: token({ id: 'x', name: 'x' }) })}`);
    for (const data of [packet, Buffer.from('bytes'), packet]) ws.send(data, () => {});
    await wait(10);
    ws.close();
  }
  for (const text of ['x', 'GET / HTTP/1.1\r\n', '\0'.repeat(9999), 'GET /realtime/?EIO=4&transport=websocket HTTP/1.1\r\nHost: a\r\nUpgrade: websocket\r\n\r\n']) {
    const raw = net.connect(port, '127.0.0.1');
    raw.on('error', () => {});
    raw.write(text);
    await wait(10);
    raw.destroy();
  }
  assert.ok(await connect('chat', '2'));
  assert.equal(server.exitCode, null);
});

test('limits floods, connections and memory', async () => {
  const { connect, server } = await start();
  const ann = await connect('chat', 'ann');
  let received = 0;
  ann.on('message', () => { received += 1; });
  const eve = await connect('chat', 'eve');
  const replies = await Promise.all(Array.from({ length: 900 }, () => ask(eve, 'message', 'ann', 'spam')));
  assert.equal(replies[899].error, 'too-fast');
  assert.ok(received <= 200, `${received} messages arrived`);
  assert.ok((await ask(ann, 'message', 'eve', 'stop')).message, 'other users are not limited');
  for (const [event, count] of [['file-chunk', 150], ['message', 1500], ['unknown', 2500]]) {
    const mal = await connect('chat', `mal-${event}`);
    for (let i = 0; i < count; i += 1) mal.emit(event, 'x', Buffer.alloc(10));
    assert.ok(await until(() => !mal.connected), event);
  }
  const many = await Promise.all(Array.from({ length: 40 }, () => connect('chat', 'tabs')));
  assert.ok(many.filter(Boolean).length <= 20);

  // Pieces of files for someone who never answers
  const memory = () => Number(/VmRSS:\s+(\d+)/.exec(require('fs').readFileSync(`/proc/${server.pid}/status`))[1]) / 1024;
  const before = memory();
  const slow = await connect('chat', 'slow');
  let most = 0;
  const pieces = [];
  slow.on('file-chunk', (id) => pieces.push(id));
  const files = await Promise.all(Array.from({ length: 5 }, () => ask(eve, 'file-start', { to: 'slow', name: 'a', type: '', size: 25e6 })));
  for (const { message } of files) {
    for (let j = 0; j < 40; j += 1) eve.emit('file-chunk', message.id, Buffer.alloc(5e5), () => {});
  }
  await until(() => { most = Math.max(most, memory()); return !eve.connected; });
  assert.equal(eve.connected, false);
  assert.ok(pieces.length <= 5 && new Set(pieces).size === pieces.length);
  assert.ok(most - before < 60, `memory grew ${Math.round(most - before)} MB`);
});

test('recheck_login ends old logins', async () => {
  const { connect } = await start({ recheck_login: 1 });
  const ann = await connect('chat', 'ann');
  let told = false;
  ann.on('login-expired', () => { told = true; });
  assert.ok(await until(() => !ann.connected, 12000));
  assert.ok(told);
});

test('wrong settings are refused', () => {
  const make = (config) => () => execFileSync(PHP, [`${__dirname}/website.php`, JSON.stringify(config), 'token', '[1,"a"]'], { stdio: 'pipe' });
  assert.throws(make({ secret: 'short' }), /32 characters/);
  assert.throws(make({ secret: SECRET, relay_only: true }), /TURN/);
  assert.throws(make({ secret: SECRET, turn_url: 'turn:x' }), /turn_secret/);
  assert.throws(make({ secret: SECRET, typo: 1 }), /typo/);
  assert.throws(make({ secret: SECRET, url: 'example.com' }), /full address/);
  make({ secret: SECRET })();
  const tags = JSON.parse(execFileSync(PHP, [`${__dirname}/website.php`, JSON.stringify({ secret: SECRET }), 'scripts', '["/t.php","a\\"b"]']));
  assert.equal(tags.match(/<script[^>]* nonce="a&quot;b">/g).length, 2);
});

test('no PHP warnings and no failed messages', () => assert.equal([...new Set(errors.split('\n'))].join('\n'), ''));
