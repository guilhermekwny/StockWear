import axios from 'axios';
import qrcode from 'qrcode-terminal';
import pkg from 'whatsapp-web.js';

const { Client, LocalAuth } = pkg;
const API_BASE_URL = process.env.API_BASE_URL || 'http://localhost:8000/api';
const TENANT_ID = process.env.TENANT_ID || '1';

const client = new Client({ authStrategy: new LocalAuth({ clientId: 'stockwear' }) });

client.on('qr', (qr) => qrcode.generate(qr, { small: true }));
client.on('ready', () => console.log('WhatsApp conectado.'));

async function notify(phone, text) {
  const chatId = `${phone.replace(/\D/g, '')}@c.us`;
  await client.sendMessage(chatId, text);
}

setInterval(async () => {
  try {
    const { data } = await axios.get(`${API_BASE_URL}/notifications/pending`, { params: { tenant_id: TENANT_ID } });
    for (const notification of data.data || []) {
      await notify(notification.customer_phone, notification.message);
      await axios.post(`${API_BASE_URL}/notifications/${notification.id}/done`);
    }
  } catch (error) {
    console.error('Erro ao processar notificações', error.message);
  }
}, 15000);

client.initialize();
