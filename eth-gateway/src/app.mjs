import Fastify from "fastify";
import { registerRoutes } from "./routes.mjs";
import { verifySignature } from "./middleware/verify-signature.mjs";

export async function buildApp() {
    const app = Fastify({
        logger: true,
        bodyLimit: 1024 * 1024
    });

    // Store the original HTTP request body.
    app.decorateRequest("rawBody", null);

    // Replace the default JSON parser.
    app.removeContentTypeParser("application/json");

    app.addContentTypeParser(
        "application/json",
        {
            parseAs: "buffer"
        },
        function (request, body, done) {
            request.rawBody = body;

            try {
                const parsed = JSON.parse(
                    body.toString("utf8")
                );

                done(null, parsed);

            } catch {
                const error = new Error(
                    "Invalid JSON request body"
                );

                error.statusCode = 400;

                done(error);
            }
        }
    );

    // Verify HMAC authentication.
    app.addHook("preHandler", async (request, reply) => {
        const path = request.raw.url.split("?")[0];

        // Public monitoring endpoints.
        if (
            request.method === "GET" &&
            (path === "/" || path === "/health")
        ) {
            return;
        }

        return verifySignature(request, reply);
    });

    await registerRoutes(app);

    return app;
}
