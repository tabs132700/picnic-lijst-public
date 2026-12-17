<?php

namespace App\Http\Controllers;

use App\Services\AssistantTools;
use App\Services\Picnic\PicnicException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * The same tools in two forms: a plain JSON API, and the Model Context Protocol
 * (Streamable HTTP, without sessions) for AI assistants.
 */
class AssistantController extends Controller
{
    private const PROTOCOLS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    private const CART_BUSY = 'The cart is being changed. Try again in a moment.';

    public function __construct(private readonly AssistantTools $tools) {}

    public function index(): JsonResponse
    {
        return response()->json(['result' => ['tools' => $this->tools->list()]]);
    }

    public function call(Request $request, string $tool): JsonResponse
    {
        if (! $this->tools->has($tool)) {
            return $this->error(404, 'unknown_tool', 'There is no tool with this name. GET /api/v1/tools lists them.');
        }

        try {
            return response()->json(['result' => $this->tools->call($tool, $request->json()->all())]);
        } catch (ValidationException $e) {
            return $this->error(400, 'invalid_input', $e->getMessage());
        } catch (PicnicException $e) {
            return $this->error($e->httpStatus(), 'picnic_failed', $e->userMessage());
        } catch (LockTimeoutException) {
            return $this->error(409, 'cart_busy', self::CART_BUSY);
        }
    }

    public function mcp(Request $request): JsonResponse|Response
    {
        $message = json_decode($request->getContent(), true);

        if (! is_array($message) || ! is_string($message['method'] ?? null)) {
            return $this->rpcError(null, -32600, 'Invalid request.', 400);
        }

        // Notifications have no id and want no answer.
        if (! isset($message['id'])) {
            return response('', 202);
        }

        $id = $message['id'];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        return match ($message['method']) {
            'initialize' => $this->rpc($id, [
                'protocolVersion' => in_array($params['protocolVersion'] ?? null, self::PROTOCOLS, true) ? $params['protocolVersion'] : self::PROTOCOLS[0],
                'capabilities' => ['tools' => (object) []],
                'serverInfo' => ['name' => 'conocido-bestel-system', 'version' => '1.0.0'],
                'instructions' => 'Search Picnic products and recipes, and fill order lists or the Picnic cart. Prices are in euro cents. Ask the user before adding anything to the cart. Orders are only placed in the Picnic app.',
            ]),
            'ping' => $this->rpc($id, (object) []),
            'tools/list' => $this->rpc($id, ['tools' => $this->tools->list()]),
            'tools/call' => $this->rpcCall($id, $params),
            default => $this->rpcError($id, -32601, 'Method not found.'),
        };
    }

    private function rpcCall(mixed $id, array $params): JsonResponse
    {
        $name = $params['name'] ?? null;

        if (! is_string($name) || ! $this->tools->has($name)) {
            return $this->rpcError($id, -32602, 'Unknown tool.');
        }

        $isError = true;

        try {
            $result = $this->tools->call($name, is_array($params['arguments'] ?? null) ? $params['arguments'] : []);
            $text = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $isError = false;
        } catch (ValidationException $e) {
            $text = $e->getMessage();
        } catch (PicnicException $e) {
            $text = $e->userMessage();
        } catch (LockTimeoutException) {
            $text = self::CART_BUSY;
        }

        return $this->rpc($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError]);
    }

    private function rpc(mixed $id, mixed $result): JsonResponse
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private function rpcError(mixed $id, int $code, string $message, int $status = 200): JsonResponse
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], $status);
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
