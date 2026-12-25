# Console Commands

Timber includes console commands you can run from your Craft project’s directory.

## Real-Time Logs

These commands power [real-time log updates](docs:feature-tour/real-time-logs) in the Logs utility. Run each as its own long-lived, supervised process.

::: reference
### `timber/logs/watch`

Watches the active `.log` files in Timber’s log catalogue and publishes an update notice whenever one changes. It follows files that are replaced or truncated, and checks every second for new daily logs. Start `timber/logs/run` first, because this command runs until you stop it or until a log changes while the Socket.IO server isn’t running. Archives, numbered rotations and `.txt` files aren’t watched.

```shell
php craft timber/logs/watch
```
:::

::: reference
### `timber/logs/run`

Starts the Socket.IO server that sends update notices to the Logs utility. It listens on `127.0.0.1` at the port set by the [`socketPort`](docs:get-started/configuration#socketport) setting, and at a second port that `timber/logs/watch` sends its updates to. It runs until you stop it. Pass `start` to start the server.

```shell
php craft timber/logs/run start
```
:::
