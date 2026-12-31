import { test } from "node:test";
import assert from "node:assert/strict";
import { createHmac } from "node:crypto";
import { handler } from "../scripts/amazon-order-events.mjs";

test("SQS relay forwards only signed UK references and returns only failed message IDs", async t => {
    const secret = "x".repeat(48);
    const endpoint = "https://shop.example/api/webhooks/orders/amazon-uk";
    Object.assign(process.env, {
        AMAZON_UK_ORDER_EVENT_SECRET: secret, AMAZON_UK_SELLER_ID: "SELLER", MIDIA_ORDER_ENDPOINT: endpoint,
    });
    const calls = [];
    t.mock.method(globalThis, "fetch", async (url, { headers, body, redirect }) => {
        assert.equal(String(url), endpoint);
        assert.equal(redirect, "error");
        assert.equal(headers["X-Midia-Signature"], createHmac("sha256", secret)
            .update(headers["X-Midia-Timestamp"] + "." + body).digest("hex"));
        calls.push(JSON.parse(body));
        return { status: calls.length === 1 ? 204 : 503 };
    });
    function record(messageId, seller = "SELLER", market = "A1F83G8C2ARO7P") {
        return { messageId, body: JSON.stringify({
            NotificationType: "ORDER_CHANGE", NotificationMetadata: { NotificationId: messageId },
            Payload: { OrderChangeNotification: { SellerId: seller, AmazonOrderId: "123-1234567-1234567",
                Summary: { MarketplaceId: market, DestinationPostalCode: "private" } } },
        }) };
    }
    const result = await handler({ Records: [record("first"), record("elsewhere", "SELLER", "US"),
        record("other", "OTHER"), record("second")] });
    assert.deepEqual(result.batchItemFailures, [{ itemIdentifier: "second" }]);
    assert.deepEqual(calls, ["first", "second"].map(notification => ({
        seller: "SELLER", market: "A1F83G8C2ARO7P", order: "123-1234567-1234567", notification,
    })));
    process.env.MIDIA_ORDER_ENDPOINT = endpoint.replace("https:", "http:");
    await assert.rejects(() => handler({ Records: [] }));
});
