<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\AgentContextService;
use App\Services\Chat\ClientService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class AcpServerCommand extends Command
{
    /**
     * The signature and name of this command.
     *
     * @var string
     */
    protected $signature = 'acp
                            {--foreground : Run in foreground with verbose logging}';

    /**
     * @var string
     */
    protected $description = 'ACP server — speak Agent Client Protocol over stdin/stdout for Zed integration';

    /**
     * State machine for the session.
     */
    private ?string $sessionId = null;

    private array $conversationHistory = [];

    /**
     * Run the ACP protocol loop.
     */
    public function handle(AgentContextService $contextService, ClientService $clientService): int
    {
        $this->info('PncAgent ACP Server listening on stdin/stdout …');

        $workspace = $contextService->getWorkspaceRoot();

        // The main loop: read line-delimited JSON from stdin, dispatch to handlers.
        while ($line = fgets(STDIN)) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $request = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            try {
                $method = $request['method'] ?? '';
                $id     = $request['id'] ?? null;

                match ($method) {
                    'initialize'         => $this->handleInitialize($request, $id),
                    'session/new'        => $this->handleSessionNew($request, $id),
                    'session/load'       => $this->handleSessionLoad($request, $id),
                    'session/prompt'     => $this->handleSessionPrompt($request, $contextService, $clientService, $workspace),
                    'notifications/exit' => $this->handleExit(),
                    default              => $this->sendErrorResponse($id, -32601, "Method not found: {$method}"),
                };
            } catch (Throwable $e) {
                $this->handleAcpError($e, $id);
            }
        }

        $this->info('ACP server shutting down.');

        return 0;
    }

    // ------------------------------------------------------------------
    // Handlers
    // ------------------------------------------------------------------

    private function handleInitialize(array $request, $id): void
    {
        $response = [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => [
                'protocolVersion' => 1,
                'capabilities'    => [
                    'experimental' => [],
                    'prompts'      => ['listChanged' => false],
                    'resources'    => ['listChanged' => false],
                    'tools'        => [
                        'listChanged' => false,
                    ],
                ],
                'serverInfo' => [
                    'name'    => 'pncagent',
                    'version' => config('app.version', 'unknown'),
                ],
            ],
        ];

        // Register tools with Zed so they appear in the UI.
        $response['result']['capabilities']['tools']['tools'] = $this->availableTools();

        $this->sendResponse($id, $response['result']);
    }

    private function handleSessionNew(array $request, $id): void
    {
        $this->sessionId  = bin2hex(random_bytes(16));
        $this->sessionId  = "sess_{$this->sessionId}";
        $this->conversationHistory = [];

        $response = [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'result'  => [
                'sessionId' => $this->sessionId,
                'title'     => 'New session',
            ],
        ];

        $this->sendResponse($id, $response['result']);
    }

    /**
     * session/load — resume a previous session.
     * For now we simply start a new session (full history replay is optional).
     */
    private function handleSessionLoad(array $request, $id): void
    {
        $this->handleSessionNew($request, $id);
    }

    /**
     * session/prompt — the core entry point.
     *
     * Each call represents one turn:
     *   - role === 'user'  → new user message (start a fresh processing cycle)
     *   - role === 'tool'  → result from a previous tool call (continue processing)
     */
    private function handleSessionPrompt(
        array $request,
        AgentContextService $contextService,
        ClientService $clientService,
        string $workspace,
    ): void {
        $params   = $request['params'] ?? [];
        $message  = $params['message'] ?? [];
        $role     = $message['role'] ?? 'user';
        $content  = $message['content'] ?? '';

        if ($role === 'tool') {
            // Accumulate tool results on the conversation history.
            $this->conversationHistory[] = [
                'role'    => 'tool',
                'content' => $content,
            ];

            // If there's a pending tool call waiting for a result,
            // the processing cycle already ran in the previous turn.
            // Nothing more to do unless you want to chain multi-step
            // tool calls, in which case you'd call processTurn() again.
            return;
        }

        // New user message — start a fresh processing turn.
        $this->conversationHistory[] = [
            'role'    => 'user',
            'content' => $content,
        ];

        $this->processTurn($content, $contextService, $clientService, $workspace);
    }

    private function handleExit(): void
    {
        // Signal the client we're done.
        fwrite(STDOUT, json_encode([
            'jsonrpc' => '2.0',
            'method'  => 'notifications/exit',
        ]) . PHP_EOL);
        fflush(STDOUT);
        exit(0);
    }

    // ------------------------------------------------------------------
    // Core processing — maps the user's message to a tool or chat reply
    // ------------------------------------------------------------------

    private function processTurn(
        string $userMessage,
        AgentContextService $contextService,
        ClientService $clientService,
        string $workspace,
    ): void {
        $intent = $this->classifyIntent($userMessage);

        // Always stream a "thinking" update so Zed shows progress.
        $this->sendUpdate('text', "Analyzing: {$userMessage}");

        try {
            match ($intent['action']) {
                'scan'         => $this->executeScan($intent, $workspace),
                'code'         => $this->executeCode($intent, $workspace, $contextService, $clientService),
                'audit'        => $this->executeAudit($intent, $workspace),
                'complete'     => $this->executeComplete($intent, $workspace),
                'stream'       => $this->executeStream($intent, $workspace),
                'run'          => $this->executeScript($intent, $workspace),
                'init'         => $this->executeInit(),
                default        => $this->executeChat($userMessage, $contextService, $clientService),
            };
        } catch (Throwable $e) {
            $this->sendUpdate('text', "Error: " . $e->getMessage());
        }

        // Mark the end of this turn.
        $this->sendUpdate('__end__');
    }

    // ------------------------------------------------------------------
    // Intent classification — maps natural language to your commands
    // ------------------------------------------------------------------

    private function classifyIntent(string $message): array
    {
        $lower = mb_strtolower($message);

        // Order matters: be specific first.
        if (str_contains($lower, 'dead.code') || str_contains($lower, 'unused code') || str_contains($lower, 'audit')) {
            return ['action' => 'audit', 'args' => ['path' => $this->extractPath($lower)]];
        }

        if (str_contains($lower, 'stream') || str_contains($lower, 'live suggestion')) {
            return ['action' => 'stream', 'args' => ['path' => $this->extractPath($lower)]];
        }

        if (str_contains($lower, 'complete') || str_contains($lower, 'autocomplete')) {
            return ['action' => 'complete', 'args' => ['file' => $this->extractFile($lower)]];
        }

        if (str_contains($lower, 'scan') || str_contains($lower, 'index') || str_contains($lower, 'dependency')) {
            return ['action' => 'scan', 'args' => ['path' => $this->extractPath($lower)]];
        }

        if (str_contains($lower, 'code') || str_contains($lower, 'tdd') || str_contains($lower, 'test') ||
            str_contains($lower, 'implement') || str_contains($lower, 'create')) {
            return ['action' => 'code', 'args' => ['task' => $message, 'path' => $this->extractPath($lower)]];
        }

        if (str_contains($lower, 'run') || str_contains($lower, 'execute') || str_contains($lower, 'script')) {
            return ['action' => 'run', 'args' => ['script' => $message]];
        }

        if (str_contains($lower, 'init') || str_contains($lower, 'initialize')) {
            return ['action' => 'init', 'args' => []];
        }

        return ['action' => 'chat', 'args' => []];
    }

    /**
     * Naive path extraction — look for a path-like token in the message.
     * Replace with a proper parser if needed.
     */
    private function extractPath(string $lowerMessage): string
    {
        if (preg_match('/(\/[\w\/\.\-]+)/', $lowerMessage, $matches)) {
            return $matches[1];
        }

        return getcwd();
    }

    private function extractFile(string $lowerMessage): string
    {
        if (preg_match('/(\/[\w\/\.\-]+\.\w+)/', $lowerMessage, $matches)) {
            return $matches[1];
        }

        return '';
    }

    // ------------------------------------------------------------------
    // Tool executors — each one calls your existing services/commands
    // ------------------------------------------------------------------

    private function executeScan(array $intent, string $workspace): void
    {
        $path = $intent['args']['path'] ?? $workspace;

        $this->requestPermission('execute', "Scanning workspace: {$path}");
        $this->sendToolCall('scan', ['path' => $path]);

        $output = shell_exec(escapeshellcmd(base_path('pncagent')) . ' scan ' . escapeshellarg($path) . ' 2>&1');

        $this->sendToolResult($output, 'scan');
    }

    private function executeCode(
        array $intent,
        string $workspace,
        AgentContextService $contextService,
        ClientService $clientService,
    ): void {
        $task = $intent['args']['task'] ?? '';
        $path = $intent['args']['path'] ?? $workspace;

        $this->sendToolCall('code', ['task' => $task, 'path' => $path]);

        // Delegate to your existing ClientService which knows how to
        // invoke the Neuron AI backend and run TDD/CTT workflows.
        $noLog = true; // ACP handles its own state management
        $result = $clientService->processInput($task, !$noLog);

        $this->sendToolResult($result['response'], 'code');
    }

    private function executeAudit(array $intent, string $workspace): void
    {
        $path = $intent['args']['path'] ?? $workspace;

        $this->requestPermission('execute', "Auditing codebase: {$path}");
        $this->sendToolCall('audit:dead-code', ['path' => $path]);

        $output = shell_exec(escapeshellcmd(base_path('pncagent')) . ' audit:dead-code ' . escapeshellarg($path) . ' 2>&1');

        $this->sendToolResult($output, 'audit:dead-code');
    }

    private function executeComplete(array $intent, string $workspace): void
    {
        $file = $intent['args']['file'] ?? '';

        if ($file === '') {
            $this->sendUpdate('text', 'Please specify a file to complete, e.g. "complete /path/to/file.php"');
            return;
        }

        $this->sendToolCall('complete', ['file' => $file]);

        $output = shell_exec(escapeshellcmd(base_path('pncagent')) . ' complete ' . escapeshellarg($file) . ' 2>&1');

        $this->sendToolResult($output, 'complete');
    }

    private function executeStream(array $intent, string $workspace): void
    {
        $path = $intent['args']['path'] ?? $workspace;

        $this->sendToolCall('stream', ['path' => $path]);

        // Stream incremental updates from the command.
        $process = proc_open(
            escapeshellcmd(base_path('pncagent')) . ' stream ' . escapeshellarg($path),
            [
                ['pipe', 'r'],
                ['pipe', 'w'],
                ['pipe', 'w'],
            ],
            $pipes,
        );

        if (is_resource($process)) {
            while (!feof($pipes[1])) {
                $line = fgets($pipes[1]);
                if ($line !== false) {
                    $this->sendUpdate('text', trim($line));
                }
            }

            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }

        $this->sendUpdate('__end__');
    }

    private function executeScript(array $intent, string $workspace): void
    {
        $script = $intent['args']['script'] ?? '';

        $this->requestPermission('execute', "Running script: {$script}");
        $this->sendToolCall('run', ['script' => $script]);

        $output = shell_exec(escapeshellcmd(base_path('pncagent')) . ' run ' . escapeshellarg($script) . ' 2>&1');

        $this->sendToolResult($output, 'run');
    }

    private function executeInit(): void
    {
        $this->requestPermission('execute', 'Initializing agent configuration');
        $this->sendToolCall('init', []);

        $output = shell_exec(escapeshellcmd(base_path('pncagent')) . ' init 2>&1');

        $this->sendToolResult($output, 'init');
    }

    /**
     * Fallback: plain chat — delegate to your existing ClientService.
     */
    private function executeChat(
        string $message,
        AgentContextService $contextService,
        ClientService $clientService,
    ): void {
        // You can optionally pass the conversation history to the client service
        // so it has context of previous turns.
        $this->sendToolCall('chat', ['message' => $message]);

        $result = $clientService->processInput($message, false);

        $this->sendToolResult($result['response'], 'chat');
    }

    // ------------------------------------------------------------------
    // ACP message helpers
    // ------------------------------------------------------------------

    /**
     * Return the list of tools Zed should know about.
     */
    private function availableTools(): array
    {
        return [
            [
                'name'        => 'scan',
                'description' => 'Scan and index workspace dependencies, declarations, and architectural wiring',
                'inputSchema' => [
                    'type'     => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'Workspace path to scan'],
                    ],
                    'required' => ['path'],
                ],
            ],
            [
                'name'        => 'code',
                'description' => 'Interactive TDD/CTT code with local Neuron AI automated self-testing',
                'inputSchema' => [
                    'type'     => 'object',
                    'properties' => [
                        'task' => ['type' => 'string', 'description' => 'The coding task'],
                        'path' => ['type' => 'string', 'description' => 'File or directory to work on'],
                    ],
                    'required' => ['task'],
                ],
            ],
            [
                'name'        => 'audit:dead-code',
                'description' => 'Scan the codebase for unused classes, methods, properties, and dead code',
                'inputSchema' => [
                    'type'     => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'Codebase to audit'],
                    ],
                    'required' => ['path'],
                ],
            ],
            [
                'name'        => 'complete',
                'description' => 'Generate inline code completion and log to the daily code log',
                'inputSchema' => [
                    'type'     => 'object',
                    'properties' => [
                        'file'    => ['type' => 'string', 'description' => 'File to complete'],
                        'context' => ['type' => 'string', 'description' => 'Surrounding context'],
                    ],
                    'required' => ['file'],
                ],
            ],
            [
                'name'        => 'stream',
                'description' => 'Stream AI suggestions live from daily code logs',
                'inputSchema' => [
                    'type'     => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'Workspace to stream from'],
                    ],
                    'required' => ['path'],
                ],
            ],
            [
                'name'        => 'run',
                'description' => 'Execute a predefined script from the agent workspace configuration',
                'inputSchema' => [
                    'type'     => 'object',
                    'properties' => [
                        'script' => ['type' => 'string', 'description' => 'Script name to execute'],
                    ],
                    'required' => ['script'],
                ],
            ],
            [
                'name'        => 'init',
                'description' => 'Initialize agent configuration directory structure and credentials',
                'inputSchema' => [
                    'type'     => 'object',
                    'properties' => [],
                ],
            ],
        ];
    }

    private function sendResponse($id, $result = null): void
    {
        $response = [
            'jsonrpc' => '2.0',
        ];

        if ($result !== null) {
            $response['id']     = $id;
            $response['result'] = $result;
        }

        $this->writeLine(json_encode($response));
    }

    private function sendErrorResponse($id, int $code, string $message): void
    {
        $this->writeLine(json_encode([
            'jsonrpc' => '2.0',
            'id'      => $id,
            'error'   => [
                'code'    => $code,
                'message' => $message,
            ],
        ]));
    }

    private function sendUpdate(string $type, string $content = ''): void
    {
        $params = [
            'session' => ['id' => $this->sessionId],
            'update'  => [
                'type' => $type,
            ],
        ];

        switch ($type) {
            case 'text':
                $params['update']['content'] = [['type' => 'text', 'text' => $content]];
                break;

            case 'tool_call':
                // Called via sendToolCall() — params already set there.
                break;

            case 'tool_result':
                // Called via sendToolResult() — params already set there.
                break;

            case '__end__':
                // No additional content — just closes the turn.
                break;

            default:
                $params['update']['content'] = [['type' => $type, 'text' => $content]];
                break;
        }

        $this->writeLine(json_encode([
            'jsonrpc' => '2.0',
            'method'  => 'session/update',
            'params'  => $params,
        ]));
    }

    /**
     * Send a tool_call update.
     */
    private function sendToolCall(string $toolName, array $arguments): void
    {
        $toolCallId = bin2hex(random_bytes(8));

        $params = [
            'session' => ['id' => $this->sessionId],
            'update'  => [
                'type'       => 'tool_call',
                'toolName'   => $toolName,
                'toolCallId' => $toolCallId,
                'arguments'  => $arguments,
            ],
        ];

        $this->writeLine(json_encode($params));
    }

    /**
     * Send a tool_result update.
     */
    private function sendToolResult(string $content, string $toolCallId): void
    {
        $params = [
            'session' => ['id' => $this->sessionId],
            'update'  => [
                'type'       => 'tool_result',
                'toolCallId' => $toolCallId,
                'content'    => [['type' => 'text', 'text' => trim($content)]],
                'isError'    => false,
            ],
        ];

        $this->writeLine(json_encode($params));
    }

    /**
     * Request user permission before a sensitive operation.
     */
    private function requestPermission(string $action, string $reason, array $details = []): void
    {
        $this->writeLine(json_encode([
            'jsonrpc' => '2.0',
            'method'  => 'session/request_permission',
            'params'  => [
                'session' => ['id' => $this->sessionId],
                'permissionRequest' => [
                    'action' => $action,
                    'reason' => $reason,
                    'details' => $details,
                ],
            ],
        ]));
    }

    private function writeLine(string $json): void
    {
        fwrite(STDOUT, $json . PHP_EOL);
        fflush(STDOUT);
    }

    private function handleAcpError(Throwable $e, $id): void
    {
        $this->sendErrorResponse($id, -32000, 'Internal error: ' . $e->getMessage());
    }
}
