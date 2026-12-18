<?php

if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

/**
 * Registry and bootstrap for the MemberPress WP-CLI command system.
 *
 * The `memberpress` root namespace is registered here, followed by the commands generated from the API
 * registry. Hand-written commands, including those of add-ons, join the tree through the
 * `mepr_cli_commands` filter.
 */
class MeprCli
{
    /**
     * The `init` priority at which the commands are registered.
     *
     * It runs after the registry is readied on priority 5.
     */
    public const REGISTER_PRIORITY = 6;

    /**
     * The WP-CLI name of the root namespace.
     */
    public const ROOT = 'memberpress';

    /**
     * Whether register() has already run.
     *
     * @var boolean
     */
    private static $registered = false;

    /**
     * Whether the command map is being built, which stops a filter callback from re-entering it.
     *
     * @var boolean
     */
    private static $building = false;

    /**
     * Loads the command classes and registers them with WP-CLI.
     *
     * Safe to call more than once; later calls, including one made by a hook while registration is
     * running, do nothing once the base classes have loaded. The base classes load all or nothing:
     * if they cannot load, that is reported, nothing is registered and the guard stays unset. Each
     * command file loads on its own, so one that fails is reported and skipped while the root
     * namespace and the other commands still register. There is no retry, since PHP keeps a file
     * that threw while loading marked as included. Each command is registered on its own too, so one
     * that cannot be is reported and skipped without affecting the others. A generated command that cannot
     * be built is reported the same way, as a WP-CLI warning on standard error.
     *
     * @return void
     */
    public static function register()
    {
        if (self::$registered || !class_exists('WP_CLI')) {
            return;
        }

        try {
            self::load_base_files();
        } catch (\Throwable $e) {
            self::report(
                sprintf(
                    'The command files could not be loaded, so no commands are registered: %s',
                    self::describe_exception($e)
                )
            );
            return;
        }

        self::$registered = true;

        add_filter('mepr_api_export_operation', ['MeprCliGenerator', 'export_operation'], 10, 2);

        self::load_command_files(__DIR__ . '/commands');

        $commands = self::commands();

        foreach ($commands as $name => $handler) {
            self::register_command($name, $handler);
        }

        /*
         * Generated commands never replace a hand-written one, whether it is a key of the map or a
         * subcommand of a hand-written class.
         */
        $generated = MeprCliGenerator::commands(static function (array $definition, \Throwable $e) {
            self::report_skipped(
                MeprCliGenerator::command_name($definition),
                sprintf('it could not be generated: %s', self::describe_exception($e))
            );
        });

        foreach ($generated as $name => $entry) {
            if (!isset($commands[$name]) && !self::is_registered($name)) {
                self::add_command($name, $entry['callable'], $entry['args']);
            }
        }
    }

    /**
     * Loads the command base classes.
     *
     * @return void
     */
    private static function load_base_files()
    {
        require_once __DIR__ . '/MeprCliCommand.php';
        require_once __DIR__ . '/MeprCliNamespace.php';
        require_once __DIR__ . '/MeprCliGeneratorException.php';
        require_once __DIR__ . '/MeprCliGenerator.php';
        require_once __DIR__ . '/MeprCliOperationCommand.php';
    }

    /**
     * Lists the command class files of a directory, in name order.
     *
     * The directory is read directly rather than globbed, so the characters of its path never act
     * as patterns.
     *
     * @param  string $directory The directory that holds the command files.
     * @return array<int, string> Full paths of the files.
     */
    private static function command_files($directory)
    {
        $names = is_dir($directory) ? scandir($directory) : false;
        $files = [];

        foreach (false === $names ? [] : $names as $name) {
            $file = $directory . '/' . $name;

            if (1 === preg_match('/^Mepr.+Command\.php$/', $name) && is_file($file)) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * Loads every command class file of a directory, reporting and skipping any that fails.
     *
     * @param  string $directory The directory that holds the command files.
     * @return void
     */
    private static function load_command_files($directory)
    {
        foreach (self::command_files($directory) as $file) {
            try {
                require_once $file;
            } catch (\Throwable $e) {
                $reason  = self::describe_exception($e);
                $message = sprintf('Skipped the command file "%s", it failed to load: %s', basename($file), $reason);
                self::report($message);
            }
        }
    }

    /**
     * Registers one command with WP-CLI, reporting and skipping it when that is not possible.
     *
     * Checking the handler can autoload classes, so both the check and the registration are
     * contained and a failure never reaches the other commands.
     *
     * @param  string $name    The command name from the command map.
     * @param  mixed  $handler The command handler from the command map.
     * @return void
     */
    private static function register_command($name, $handler)
    {
        try {
            $registrable = self::is_registrable($handler);
        } catch (\Throwable $e) {
            self::report_skipped($name, sprintf('its handler could not be checked: %s', self::describe_exception($e)));
            return;
        }

        if (!$registrable) {
            self::report_skipped($name, 'its handler from the mepr_cli_commands filter cannot be called');
            return;
        }

        self::add_command($name, $handler);
    }

    /**
     * Adds a command to WP-CLI, reporting and skipping it when WP-CLI rejects it.
     *
     * @param  string               $name    The full command name.
     * @param  mixed                $handler The command handler.
     * @param  array<string, mixed> $args    The WP-CLI command arguments.
     * @return void
     */
    private static function add_command($name, $handler, array $args = [])
    {
        try {
            WP_CLI::add_command($name, $handler, $args);
        } catch (\Throwable $e) {
            self::report_skipped($name, sprintf('WP-CLI could not register it: %s', self::describe_exception($e)));
        }
    }

    /**
     * Whether WP-CLI already holds a command at the given path.
     *
     * @param string $name The full command name, for example `memberpress member get`.
     *
     * @return boolean
     */
    private static function is_registered($name)
    {
        $command = WP_CLI::get_root_command();

        foreach (explode(' ', $name) as $part) {
            $subcommands = $command->get_subcommands();

            if (!isset($subcommands[$part])) {
                return false;
            }

            $command = $subcommands[$part];
        }

        return true;
    }

    /**
     * Reports a command that was skipped, without halting the other commands.
     *
     * The sentence ends with a single period, whatever the reason ends with.
     *
     * @param  string $name   The full command name.
     * @param  string $reason Why the command was skipped.
     * @return void
     */
    private static function report_skipped($name, $reason)
    {
        self::report(sprintf('Skipped the "%s" command, %s.', $name, rtrim($reason, '.')));
    }

    /**
     * Reports a problem with the command map, without halting.
     *
     * It is shown as a WP-CLI warning, which goes to stderr and so never mixes with the output of
     * a command run with --format=json or --porcelain.
     *
     * @param  string $message What is wrong.
     * @return void
     */
    private static function report($message)
    {
        if (class_exists('WP_CLI')) {
            WP_CLI::warning($message);
        }
    }

    /**
     * Whether WP-CLI can register a handler.
     *
     * WP_CLI::add_command() halts every `wp` command on a handler it cannot resolve, so anything it
     * would reject is skipped before it gets there. It accepts a callable (closure, function name,
     * invokable object, static or instance [object, method] pair), an existing class name, any
     * object, and a [class name, method] pair, including an instance method, which is not callable
     * without an object.
     *
     * @param  mixed $handler A handler from the command map.
     * @return boolean
     */
    private static function is_registrable($handler)
    {
        return is_callable($handler)
            || (is_string($handler) && class_exists($handler))
            || is_object($handler)
            || self::is_class_method_pair($handler);
    }

    /**
     * Whether a handler is a [class name, method] pair that WP-CLI accepts.
     *
     * Delegates to the WP-CLI helper that add_command() uses and falls back to the same check
     * when the helper is not loaded.
     *
     * @param  mixed $handler A handler from the command map.
     * @return boolean
     */
    private static function is_class_method_pair($handler)
    {
        if (function_exists('WP_CLI\\Utils\\is_valid_class_and_method_pair')) {
            return \WP_CLI\Utils\is_valid_class_and_method_pair($handler);
        }

        return is_array($handler)
            && 2 === count($handler)
            && is_string($handler[0])
            && is_string($handler[1])
            && class_exists($handler[0])
            && method_exists($handler[0], $handler[1]);
    }

    /**
     * Builds the command map of WP-CLI command name to handler.
     *
     * Add-ons append hand-written commands through the `mepr_cli_commands` filter. Keys are full
     * command paths, each `memberpress` or starting with `memberpress `, and values are anything
     * WP_CLI::add_command() accepts. Names are case sensitive and are normalised by trimming them
     * and collapsing runs of whitespace to one space. A name outside the `memberpress` tree, or one
     * that repeats an earlier name after normalising, is reported and skipped. A leaf
     * `memberpress user-files` collides with the `memberpress user-files cleanup` command, and the
     * outcome depends on the handler: WP-CLI keeps the existing command, merges the subcommands of
     * a class handler, or throws when the parent cannot have subcommands. A filter that throws, or
     * returns something other than an array, is reported and replaced by the default map. Entries
     * whose key is not a non-empty string are reported and dropped, and a missing or replaced
     * `memberpress` root is reported and restored, since every other command attaches to it.
     *
     * @return array<string, mixed>
     */
    public static function commands()
    {
        $defaults = [
            self::ROOT                 => 'MeprCliNamespace',
            self::ROOT . ' docs'       => 'MeprCliDocsCommand',
            self::ROOT . ' doctor'     => 'MeprCliDoctorCommand',
            self::ROOT . ' setup'      => 'MeprCliSetupCommand',
            self::ROOT . ' user-files' => 'MeprCliUserFilesCommand',
        ];

        if (self::$building) {
            return $defaults;
        }

        self::$building = true;

        try {
            /**
             * Filters the MemberPress WP-CLI command map.
             *
             * Runs on `init` at priority MeprCli::REGISTER_PRIORITY, after the operation registry is
             * readied. Return the whole map as an array of command name to handler, adding to the
             * received map and keeping its `memberpress` root entry, which every other command attaches to.
             * Command names must be `memberpress` or start with `memberpress `, and are normalised by
             * trimming and collapsing whitespace; other names are skipped. Do not register a leaf
             * `memberpress user-files`, which collides with the `memberpress user-files cleanup` command.
             * The outcome of that collision depends on the handler.
             * Callbacks must not call MeprCli::commands(); a nested call skips the filter and
             * returns only the default map.
             *
             * @param array<string, mixed> $commands Map of command name to handler.
             *
             * @return array<string, mixed> The command map.
             */
            $commands = MeprHooks::apply_filters('mepr_cli_commands', $defaults);
        } catch (\Throwable $e) {
            self::report(sprintf(
                'The mepr_cli_commands filter threw, so the defaults are used: %s',
                self::describe_exception($e)
            ));
            return $defaults;
        } finally {
            self::$building = false;
        }

        if (!is_array($commands)) {
            self::report('The mepr_cli_commands filter must return an array, so the default commands are used.');
            return $defaults;
        }

        $commands = self::normalise_names($commands);

        if (!isset($commands[self::ROOT])) {
            self::report_skipped(self::ROOT, 'it was removed by the filter, so it is restored');
            return [self::ROOT => $defaults[self::ROOT]] + $commands;
        }

        $problem = self::root_handler_problem($commands[self::ROOT]);
        if (null !== $problem) {
            self::report_skipped(self::ROOT, sprintf('%s, so it is restored', $problem));
            $commands[self::ROOT] = $defaults[self::ROOT];
        }

        return $commands;
    }

    /**
     * Normalises the names of a command map, reporting and dropping the ones that cannot be used.
     *
     * @param  array<mixed, mixed> $commands The command map from the filter.
     * @return array<string, mixed>
     */
    private static function normalise_names(array $commands)
    {
        $normalised = [];

        foreach ($commands as $name => $handler) {
            if (!is_string($name) || '' === trim($name)) {
                self::report_skipped((string) $name, 'its name from the filter is not a non-empty string');
                continue;
            }

            $key = (string) preg_replace('/\s+/', ' ', trim($name));

            if (self::ROOT !== $key && 0 !== strpos($key, self::ROOT . ' ')) {
                self::report_skipped($name, 'it is outside the memberpress command tree');
                continue;
            }

            if (array_key_exists($key, $normalised)) {
                self::report_skipped($name, sprintf('it repeats "%s" after normalising its name', $key));
                continue;
            }

            $normalised[$key] = $handler;
        }

        return $normalised;
    }

    /**
     * Describes what is wrong with the root handler, or null when it is usable.
     *
     * @param  mixed $handler The root handler from the command map.
     * @return string|null
     */
    private static function root_handler_problem($handler)
    {
        try {
            return self::is_namespace_handler($handler) ? null : 'its handler was replaced by the filter';
        } catch (\Throwable $e) {
            return sprintf('its handler could not be checked: %s', self::describe_exception($e));
        }
    }

    /**
     * Whether a handler is the root namespace class, a subclass of it or an instance of either.
     *
     * @param  mixed $handler A handler from the command map.
     * @return boolean
     */
    private static function is_namespace_handler($handler)
    {
        if (is_object($handler)) {
            return $handler instanceof MeprCliNamespace;
        }

        /*
         * The default handler is matched by name, since its class file loads only when the commands
         * are registered, and any other class name is checked for being a subclass.
         */
        return 'MeprCliNamespace' === $handler || (is_string($handler) && is_a($handler, 'MeprCliNamespace', true));
    }

    /**
     * Resolves the acting user for a command.
     *
     * WP-CLI applies `--user` after `plugins_loaded`, so this runs when a command executes. Any
     * user already set as the current user counts as explicit and suppresses the fallback. With none
     * set, the lowest-ID administrator is the `fallback` user, or id 0 when the site has none, which
     * the runner refuses. The fallback is per site, so on multisite a super admin with no role on
     * the site resolves to 0. The current user is not changed; the runner switches to the returned id.
     *
     * @return array{user_id: int, user_source: string}
     */
    public static function ensure_cli_user()
    {
        $current = (int) get_current_user_id();

        if ($current > 0) {
            return [
                'user_id'     => $current,
                'user_source' => 'explicit',
            ];
        }

        $admins = get_users([
            'role'    => 'administrator',
            'number'  => 1,
            'fields'  => 'ID',
            'orderby' => 'ID',
            'order'   => 'ASC',
        ]);

        return [
            'user_id'     => empty($admins) ? 0 : (int) reset($admins),
            'user_source' => 'fallback',
        ];
    }

    /**
     * Describes an exception for a report: its class, plus its message when WP_DEBUG is on or when it is
     * a MeprCliGeneratorException, whose message only describes the operation's `meta.cli` settings.
     * Anonymous classes are reported as '<Parent>@anonymous' on every PHP version, without a file path.
     *
     * @param  \Throwable $e The exception.
     * @return string
     */
    private static function describe_exception(\Throwable $e)
    {
        $class = get_class($e);

        if (false !== strpos($class, '@anonymous')) {
            $class = get_parent_class($e) . '@anonymous';
        }

        $show_message = $e instanceof MeprCliGeneratorException || (defined('WP_DEBUG') && WP_DEBUG);

        return $show_message ? sprintf('%s: %s', $class, $e->getMessage()) : $class;
    }
}
