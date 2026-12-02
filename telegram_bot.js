const TelegramBot = require('node-telegram-bot-api');

const token = process.env.BOT_TOKEN;
if (!token) {
    console.error('BOT_TOKEN set nahi hai');
    process.exit(1);
}

const bot = new TelegramBot(token, { polling: true });

bot.onText(/\/start/, (msg) => {
    bot.sendMessage(msg.chat.id, '👋 Bot live hai! Kuch bhi likho, main wapas bhejunga.');
});

bot.on('message', (msg) => {
    if (msg.text && !msg.text.startsWith('/')) {
        bot.sendMessage(msg.chat.id, msg.text);
    }
});

console.log('Telegram bot polling shuru ho gaya');
