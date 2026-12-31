import { createHmac } from "node:crypto";

// AWS Lambda for an SP-API ORDER_CHANGE SQS subscription. Enable ReportBatchItemFailures.
export async function handler({ Records }) {
    const { AMAZON_UK_ORDER_EVENT_SECRET: secret, AMAZON_UK_SELLER_ID: seller, MIDIA_ORDER_ENDPOINT: url } = process.env;
    const endpoint = new URL(url);
    if (endpoint.protocol !== "https:" || endpoint.pathname !== "/api/webhooks/orders/amazon-uk" ||
        endpoint.username || endpoint.password || endpoint.search || endpoint.hash || !seller || !secret || secret.length < 32) {
        throw new Error("Check the order event destination and secret.");
    }
    const batchItemFailures = [];
    for (const record of Records) {
        try {
            const message = JSON.parse(record.body);
            if (message.NotificationType !== "ORDER_CHANGE") continue;
            const event = message.Payload.OrderChangeNotification;
            const market = event.Summary.MarketplaceId;
            if (event.SellerId !== seller || market !== "A1F83G8C2ARO7P") continue;
            const order = event.AmazonOrderId;
            const notification = message.NotificationMetadata.NotificationId;
            if (!notification || !/^\d{3}-\d{7}-\d{7}$/.test(order)) throw new Error();
            const body = JSON.stringify({ order, seller, market, notification });
            const time = String(Math.floor(Date.now() / 1000));
            const signature = createHmac("sha256", secret).update(time + "." + body).digest("hex");
            const response = await fetch(endpoint, {
                method: "POST", redirect: "error", signal: AbortSignal.timeout(8000), body,
                headers: { "Content-Type": "application/json", "X-Midia-Timestamp": time, "X-Midia-Signature": signature },
            });
            if (response.status !== 204) throw new Error();
        } catch {
            batchItemFailures.push({ itemIdentifier: record.messageId });
        }
    }
    return { batchItemFailures };
}
