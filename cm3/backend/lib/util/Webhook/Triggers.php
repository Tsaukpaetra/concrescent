<?php

namespace CM3_Lib\util\Webhook;

use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * Discovers and instantiates webhook trigger classes.
 *
 * Scans the Webhook\Trigger folder for classes that extend AbstractTrigger,
 * sorts them by priority, and provides lazy instantiation via PHP-DI.
 */
class Triggers
{
    /** @var array<string, class-string<AbstractTrigger>>|null */
    private ?array $triggerMap = null;

    public function __construct(
        private ContainerInterface $container,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Returns all available trigger names, sorted by priority (ascending).
     * Does not instantiate any trigger classes.
     *
     * @return string[] e.g., ['payloadAsQuery', 'fireCondition', 'sign']
     */
    public function getAvailableTriggerNames(): array
    {
        return array_keys($this->discoverTriggers());
    }

    /**
     * Instantiates a single trigger by its name via PHP-DI autowiring.
     *
     * Wraps container resolution in a guard so a compile-time or
     * dependency failure does not crash the whole request.
     *
     * @throws \RuntimeException if instantiation fails
     */
    public function getTrigger(string $name): AbstractTrigger
    {
        $map = $this->discoverTriggers();

        if (!isset($map[$name])) {
            throw new InvalidArgumentException("Unknown webhook trigger: '{$name}'");
        }

        try {
            return $this->container->get($map[$name]);
        } catch (\Throwable $e) {
            $this->logger->error('Trigger instantiation failed', [
                'triggerName' => $name,
                'triggerClass' => $map[$name],
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw new \RuntimeException(
                'Failed to instantiate trigger ' . $name . ': ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * Scans the Trigger folder once, sorts classes by static priority,
     * and maps [name => className].
     *
     * @return array<string, class-string<AbstractTrigger>>
     */
    private function discoverTriggers(): array
    {
        if ($this->triggerMap !== null) {
            return $this->triggerMap;
        }

        /** @var array<class-string<AbstractTrigger>> $classes */
        $classes = [];

        foreach (glob(__DIR__ . '/Trigger/*.php') ?: [] as $file) {
            $className = __NAMESPACE__ . '\\Trigger\\' . basename($file, '.php');

            try {
                if (!class_exists($className)) {
                    continue;
                }
                $reflection = new ReflectionClass($className);
                if ($reflection->isAbstract() || !$reflection->isSubclassOf(AbstractTrigger::class)) {
                    $this->logger->debug('Skipped non-Trigger class in Trigger directory.', [
                        'file' => $file,
                        'className' => $className
                    ]);
                    continue;
                }

                $classes[] = $className;
            } catch (\Throwable $e) {
                // Parse error during autoload — class file has syntax issues
                $this->logger->error('Trigger file parse error during autoload', [
                    'triggerFile' => $file,
                    'triggerClass' => $className,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
                continue;
            }
        }

        // Sort class strings ascending by static priority once during discovery
        usort(
            $classes,
            static fn(string $a, string $b): int => $a::getPriority() <=> $b::getPriority()
        );

        // Build the ordered [triggerName => className] map
        $this->triggerMap = [];
        foreach ($classes as $className) {
            $triggerName = $className::getName();
            if (isset($this->triggerMap[$triggerName])) {
                $this->logger->warning('Duplicate webhook trigger name ignored', [
                    'triggerName' => $triggerName,
                    'existingClass' => $this->triggerMap[$triggerName],
                    'ignoredClass' => $className,
                ]);
                continue;
            }
            $this->triggerMap[$triggerName] = $className;
        }

        $this->logger->debug('Triggers discovered', [
            'triggerMap' => $this->triggerMap,
        ]);
        return $this->triggerMap;
    }
}
