// The PHP server only speaks WebSocket
import { io as connect } from '../node_modules/socket.io-client/dist/socket.io.esm.min.js';

export const io = (address, options) => connect(address, { ...options, transports: ['websocket'] });
