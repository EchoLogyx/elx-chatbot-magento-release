This is a read-only release mirror. Install with `composer require elx/chatbot-connector`. Issues and pull requests are not accepted here; for support email support@elxchatbot.ai.

# ELX Chatbot Connector for Magento 2

Connects a Magento 2 store to [ELX Chatbot](https://app.elxchatbot.ai). The module:

- adds the ELX chatbot to your storefront,
- publishes a JSON product feed that ELX Chatbot uses to answer product questions,
- gives the chatbot a REST endpoint to look up a customer's orders.

## Requirements

- Magento Open Source or Adobe Commerce 2.4.4 or later
- PHP 8.1 or later
- Magento cron running (the product feed is refreshed by cron)
- An ELX Chatbot account and its secret key, from the [ELX Chatbot dashboard](https://app.elxchatbot.ai)

## Installation

From the Magento root:

```bash
composer require elx/chatbot-connector
bin/magento module:enable Elx_Chatbot
bin/magento setup:upgrade
bin/magento cache:flush
```

In production mode, also run:

```bash
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
```

## Setup

Open the Magento admin and go to **ELX Chatbot** in the main menu.

### 1. Connect the store

Paste the secret key from your ELX Chatbot dashboard and click **Connect & Verify**. When the store is connected, the chatbot appears on the storefront.

### 2. Publish the product feed

Click **Update Product Feed**. The module writes the feed to `pub/media/elxchatbot/feeds/feed.json` and sends its URL to ELX Chatbot.

Under **Update Interval**, choose **Hourly** or **Daily**. Magento cron then rebuilds the feed on that schedule.

The feed contains enabled products that are visible in the catalog. Configurable products list their child products as variants.

### 3. Connect order data (optional)

This lets the chatbot answer questions such as "Where is my order?". A customer gets an order only by giving both the order number and the email address the order was placed with.

1. Go to **Stores > Configuration > Services > OAuth > Consumer Settings** and set **Allow OAuth Access Tokens to be used as standalone Bearer tokens** to **Yes**.
2. Go to **System > Extensions > Integrations** and click **Add New Integration**.
3. On the **API** tab, set **Resource Access** to **Custom** and select **ELX Chatbot > Order API Access** only.
4. Save the integration, then click **Activate** and **Allow**.
5. Copy the **Access Token**. On the ELX Chatbot page, click **Access Token**, paste it and click **Update**.

### Other settings

- **Chatbot script**: turns the chatbot on or off on the storefront. The product feed and order lookup stay connected.
- **ELX secret**: replace the secret key, or disconnect the store.
- **Advanced settings > Sale quantity attribute**: leave this empty unless your catalog price is the price of one unit and products are sold in packs. Enter the code of the product attribute that holds the pack size, and the feed price becomes the unit price multiplied by the pack size. Click **Update Product Feed** after saving.

## Updating

```bash
composer update elx/chatbot-connector
bin/magento setup:upgrade
bin/magento cache:flush
```

## Uninstalling

Disconnect the store on the ELX Chatbot page first, then:

```bash
bin/magento module:disable Elx_Chatbot
composer remove elx/chatbot-connector
bin/magento setup:upgrade
bin/magento cache:flush
```

## Support

Email [support@elxchatbot.ai](mailto:support@elxchatbot.ai).

## License

[OSL-3.0](https://opensource.org/license/osl-3-0)
