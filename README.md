This is a read-only release mirror. Install with `composer require elx/chatbot-connector`. Issues and pull requests are not accepted here; for support email support@elxchatbot.ai.

# ELX Chatbot Store Connector

ELX Chatbot Store Connector (module `Elx_Chatbot`) connects an Adobe Commerce or Magento Open Source store to the [ELX Chatbot](https://www.elxchatbot.ai) platform. It shares your product catalog and order status data with ELX Chatbot, and adds the ELX Chatbot widget to your storefront automatically.

## Requirements

- Adobe Commerce or Magento Open Source 2.4.x
- PHP 8.3
- Magento cron running
- An ELX Chatbot account with a Secret Key. [Create an account](https://app.elxchatbot.ai/register/).

## Installation

### Composer (recommended)

From the Magento root:

```bash
composer require elx/chatbot-connector
bin/magento module:enable Elx_Chatbot
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f   # production mode only
bin/magento cache:flush
```

### Manual installation

Copy the module files to `app/code/Elx/Chatbot`, so that `app/code/Elx/Chatbot/registration.php` exists, then run the same `bin/magento` commands as above.

## Cron

The product feed is rebuilt by the cron job `elx_chatbot_feed_generate`. Make sure Magento cron is running.

After installation the job runs once a day at midnight. Choose a different **Update Interval** on the ELX Chatbot page to change this.

## Connect your store

In the Magento admin, open **ELX Chatbot** in the main menu, paste your Secret Key and click **Connect & Verify**.

Connecting also adds the ELX Chatbot widget to the storefront automatically. You can turn the widget off with the **Chatbot script** switch on the same page.

## Product feed

Click **Update Product Feed** to build the feed and send its URL to ELX Chatbot. The feed index is written to `pub/media/elxchatbot/feeds/feed.json`, with the products in `feed-1.json`, `feed-2.json` and so on (1,000 products per file). `pub/media` must be writable by the web server and by cron.

**Update Interval** sets how often cron rebuilds the feed: **Hourly** or **Daily**.

The feed contains enabled products that are visible in the catalog. Configurable products list their child products as variants.

## Order data (optional)

This lets the chatbot answer order status questions. A customer gets an order only by giving both the order number and the email address the order was placed with.

1. Go to **Stores > Configuration > Services > OAuth > Consumer Settings** and set **Allow OAuth Access Tokens to be used as standalone Bearer tokens** to **Yes**.
2. Go to **System > Extensions > Integrations** and click **Add New Integration**.
3. On the **API** tab, set **Resource Access** to **Custom** and select **ELX Chatbot > API Access > Order API Access**.
4. Save the integration, then click **Activate** and **Allow**.
5. Copy the **Access Token**. The Consumer Key, Consumer Secret and Access Token Secret are not needed.
6. On the ELX Chatbot page, in the **Order Data** section, click **Access Token**, paste the token and click **Update**.

## Other settings

- **ELX secret**: replace the Secret Key, or disconnect the store.
- **Advanced settings > Sale quantity attribute**: leave this empty unless your catalog price is the price of one unit and products are sold in packs. Enter the code of the product attribute that holds the pack size, and the feed price becomes the unit price multiplied by the pack size. Click **Update Product Feed** after saving.

## Staging and testing

By default the module talks to the production ELX Chatbot services. A staging or development store can point it at other ELX servers in `app/etc/env.php`:

```php
'elx_chatbot' => [
    'api_base'      => 'https://staging-api.example.com',
    'script_url'    => 'https://staging-script.example.com/chatBot.js',
    'dashboard_url' => 'https://staging-app.example.com',
],
```

Each key is optional; a missing or empty value uses the production address. Run `bin/magento cache:flush` after changing it. To go back to production, remove the `elx_chatbot` block and flush the cache again. Production stores should not have this block.

The storefront Content Security Policy only allows the production script host, so on checkout pages a staging script may be blocked.

## Updating

```bash
composer update elx/chatbot-connector
bin/magento setup:upgrade
bin/magento setup:di:compile                  # production mode only
bin/magento setup:static-content:deploy -f    # production mode only
bin/magento cache:flush
```

## Uninstall

Click **Disconnect** on the ELX Chatbot page first. Then remove the module:

```bash
composer remove elx/chatbot-connector
bin/magento setup:upgrade
bin/magento cache:flush
```

For a manual installation, run `bin/magento module:disable Elx_Chatbot`, delete `app/code/Elx/Chatbot`, then run `bin/magento setup:upgrade`.

The `elxchatbot_settings` database table and the feed files in `pub/media/elxchatbot/feeds/` are not removed automatically. If you upgraded from version 1.0.6 or earlier, an old feed may also remain in `pub/feeds/`.

## License

Proprietary. Copyright (c) EchoLogyx Ltd. All rights reserved. See the [ELX Chatbot Store Connector License Agreement](https://www.elxchatbot.ai/privacy-policy) (section 10.2).

Versions 1.0.7 and earlier were distributed under OSL-3.0. Version 1.0.8 and later are proprietary; see https://www.elxchatbot.ai/privacy-policy (section 10.2).

## Support

- Email: [support@elxchatbot.ai](mailto:support@elxchatbot.ai)
- Website: [www.elxchatbot.ai](https://www.elxchatbot.ai)
