# Telegram notifications

Sansom sends each new in-app notification to the user's linked Telegram chat. Linking is account-specific and can be removed from the Notifications page.

## Configure the bot

The bot token belongs in `BackEnd/.env` as `TELEGRAM_BOT_TOKEN`. Keep it private. Set `TELEGRAM_BOT_USERNAME=SonSomSavingBot`; a webhook secret is generated in the local environment during setup.

For local development, run the Telegram long-polling listener in a second terminal:

```sh
php artisan telegram:poll --delete-webhook
```

Leave it running while Sansom is running. Then open Sansom's Notifications page, choose **Connect Telegram**, open the Telegram link, and tap **Start** within 15 minutes. New notifications will then be delivered to that chat. Use **Disconnect** to stop delivery.

For deployment, Telegram can send updates directly to a public HTTPS backend instead. Set `APP_URL` to that backend URL, then register the webhook:

```sh
php artisan config:clear
php artisan telegram:set-webhook
```

The webhook path is `/api/telegram/webhook`. If the public URL differs from `APP_URL`, pass it to the command:

```sh
php artisan telegram:set-webhook https://api.example.com/api/telegram/webhook
```

After the webhook is registered, use the same **Connect Telegram** and **Start** flow; no polling listener is needed.
