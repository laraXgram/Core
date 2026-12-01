<?php

namespace LaraGram\Foundation\Console;

use LaraGram\Console\Attribute\AsCommand;
use LaraGram\Container\Container;
use LaraGram\Laraquest\Websocket\Client;
use LaraGram\Laraquest\Websocket\Transport;
use LaraGram\Laraquest\Websocket\WebsocketException;
use LaraGram\Request\ConnectionResolver;
use LaraGram\Request\Request as BotRequest;
use LaraGram\Support\Facades\Facade;
use function LaraGram\Support\php_binary;

#[AsCommand(name: 'websocket')]
class WebsocketCommand extends PollCommand
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'websocket
                            {--c|connection=* : The bot connections to subscribe (the default one, or every one when it is "auto")}
                            {--drop-pending : Skip the updates that arrived before the subscription started}
                            {--delete-webhook : Delete the webhook of a connection that has one, instead of failing}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Receive bot updates over a WebSocket subscription of the LaraGram API Server';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $connections = $this->connections();

        if ($connections === null) {
            return self::FAILURE;
        }

        if ($connections === []) {
            $this->components->error('No bot connection with a token is configured.');

            return self::FAILURE;
        }

        if (count($connections) > 1 && config('bot.default') !== 'auto') {
            $this->components->warn('Set the default bot connection to "auto" (BOT_CONNECTION=auto) so each update is handled with the bot it was sent to.');
        }

        $this->trap(fn () => [SIGINT, SIGTERM], fn () => $this->shouldStop = true);

        return count($connections) === 1
            ? $this->poll($connections[0])
            : $this->pollEach($connections);
    }

    /**
     * Subscribe a single connection and handle its updates in this process,
     * one after another, each in a fresh application, like a webhook request.
     * The calls an update makes go over the same subscription.
     *
     * @param  string  $connection
     * @return int
     */
    protected function poll(string $connection)
    {
        // calls of this process go over its own subscription, never through a hub
        Transport::disableHub();

        if (! $this->prepare($connection)) {
            return self::FAILURE;
        }

        $client = new Client((string) config('bot.api_server.endpoint', 'https://api.telegram.org'), (string) config("bot.connections.{$connection}.token"), $this->subscriptionQuery($connection));

        try {
            $client->connect();
        } catch (WebsocketException $e) {
            $this->components->error($this->describeFailure($connection, $e));

            return self::FAILURE;
        }

        Transport::attach($client);

        $this->components->info("Receiving the updates of the [{$connection}] connection over WebSocket.");
        $this->comment('  <fg=yellow;options=bold>Press Ctrl+C to stop</>');
        $this->newLine();

        try {
            while (! $this->shouldStop) {
                try {
                    $update = $client->nextUpdate(1.0);
                } catch (WebsocketException $e) {
                    $this->components->error($this->describeFailure($connection, $e));

                    return self::FAILURE;
                }

                if ($update !== null) {
                    $this->handleUpdate($connection, $update);
                }
            }
        } finally {
            Transport::detach($client);
            // the updates received but not handed out are sent again to the next subscription
            $client->close();
        }

        $this->components->info("Stopped receiving the updates of the [{$connection}] connection.");

        return self::SUCCESS;
    }

    /**
     * Handle an update in a fresh application, as the webhook entry point would.
     *
     * @param  string  $connection
     * @param  array  $update
     * @return void
     */
    protected function handleUpdate(string $connection, array $update)
    {
        $startedAt = microtime(true);
        $console = $this->laragram;
        $failed = false;

        $argv = ['', json_encode($update), json_encode([
            ConnectionResolver::SERVER_VARIABLE => $connection,
            'REQUEST_TIME' => time(),
            'REQUEST_TIME_FLOAT' => $startedAt,
        ])];

        ob_start();

        try {
            $app = require $console->bootstrapPath('app.php');

            $app->handleRequest(BotRequest::createFromBase($argv));
        } catch (\Throwable $e) {
            $failed = true;
            $error = $e;
        } finally {
            $output = ob_get_clean();

            // back to this command's application
            Container::setInstance($console);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($console);

            unset($app);
            gc_collect_cycles();
        }

        $this->writeLine($update, $startedAt, $failed);

        foreach (array_filter(explode("\n", (string) $output)) as $line) {
            $this->output->writeln('  <fg=gray>'.trim($line).'</>');
        }

        if (isset($error)) {
            $this->output->writeln("  <fg=red>{$error->getMessage()}</>");
        }
    }

    /**
     * The parameters the subscription is opened with.
     *
     * @param  string  $connection
     * @return array<string, string>
     */
    protected function subscriptionQuery(string $connection)
    {
        $query = [];
        $allowed = config("bot.connections.{$connection}.allowed_updates");

        if (is_array($allowed) && $allowed !== ['*']) {
            $query['allowed_updates'] = json_encode(array_values($allowed));
        }

        if ($this->option('drop-pending')) {
            $query['drop_pending_updates'] = 'true';
        }

        return $query;
    }

    /**
     * Explain why a subscription can't go on.
     *
     * @param  string  $connection
     * @param  \LaraGram\Laraquest\Websocket\WebsocketException  $e
     * @return string
     */
    protected function describeFailure(string $connection, WebsocketException $e)
    {
        if ($e->isUnsupported()) {
            $endpoint = config('bot.api_server.endpoint');

            return "[{$connection}] The Bot API server at {$endpoint} does not support WebSocket subscriptions. Use the LaraGram API Server, or set API_MODE to webhook or polling.";
        }

        if ($e->closeCode === 4409) {
            return "[{$connection}] Another WebSocket subscription of this bot took over.";
        }

        return "[{$connection}] {$e->getMessage()}";
    }

    /**
     * Get the command that subscribes the given connection on its own.
     *
     * @param  string  $connection
     * @return list<string>
     */
    protected function pollCommand(string $connection)
    {
        return array_values(array_filter([
            php_binary(),
            base_path('laragram'),
            'websocket',
            '--connection='.$connection,
            $this->option('drop-pending') ? '--drop-pending' : null,
            $this->option('delete-webhook') ? '--delete-webhook' : null,
            $this->output->isDecorated() ? '--ansi' : '--no-ansi',
        ]));
    }
}
