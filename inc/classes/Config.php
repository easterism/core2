<?php
/**
 * Created by PhpStorm.
 * User: easter
 * Date: 01.12.23
 * Time: 17:47
 */

namespace Core2;
require_once "ConfigIniReader.php";
/**
 * Class Config
 * backward compatibility for Zend_Config
 * @package Core2
 */
class Config implements \Countable, \Iterator, \ArrayAccess
{
    /**
     * Whether modifications to configuration data are allowed.
     *
     * @var bool
     */
    protected $allowModifications;

    /**
     * Data within the configuration.
     *
     * @var array
     */
    protected $data = [];

    /**
     * Used when unsetting values during iteration to ensure we do not skip
     * the next element.
     *
     * @var bool
     */
    protected $skipNextIteration = false;

    /**
     * Parsed INI sections cache used while resolving stage sections.
     *
     * @var array
     */
    private $sections = [];


    /**
     * @param array $config
     * @param bool $allowModifications
     */
    public function __construct(array $config = [], $allowModifications = true)
    {
        $this->allowModifications = (bool) $allowModifications;

        foreach ($config as $key => $value) {
            if (is_array($value)) {
                $this->data[$key] = new static($value, $this->allowModifications);
            } else {
                $this->data[$key] = $value;
            }
        }
    }

    /**
     * Retrieve a value and return $default if there is no element set.
     *
     * @param string $name
     * @param mixed $default
     * @return mixed
     */
    public function get($name, $default = null)
    {
        if (array_key_exists($name, $this->data)) {
            return $this->data[$name];
        }

        return $default;
    }

    public function __get($name)
    {
        return $this->get($name);
    }

    public function __set($name, $value)
    {
        if ($this->allowModifications) {
            if (is_array($value)) {
                $value = new static($value, true);
            }

            if (null === $name) {
                $this->data[] = $value;
            } else {
                $this->data[$name] = $value;
            }
        } else {
            throw new \RuntimeException('Config is read only');
        }
    }

    public function __clone()
    {
        $array = [];

        foreach ($this->data as $key => $value) {
            if ($value instanceof self) {
                $array[$key] = clone $value;
            } else {
                $array[$key] = $value;
            }
        }

        $this->data = $array;
    }

    /**
     * Return an associative array of the stored data.
     *
     * @return array
     */
    public function toArray()
    {
        $array = [];
        $data  = $this->data;

        foreach ($data as $key => $value) {
            if ($value instanceof self) {
                $array[$key] = $value->toArray();
            } else {
                $array[$key] = $value;
            }
        }

        return $array;
    }

    public function __isset($name)
    {
        return isset($this->data[$name]);
    }

    public function __unset($name)
    {
        if (!$this->allowModifications) {
            throw new \InvalidArgumentException('Config is read only');
        } elseif (isset($this->data[$name])) {
            unset($this->data[$name]);
            $this->skipNextIteration = true;
        }
    }

    public function count(): int
    {
        return count($this->data);
    }

    public function current(): mixed
    {
        $this->skipNextIteration = false;
        return current($this->data);
    }

    public function key(): mixed
    {
        return key($this->data);
    }

    public function next(): void
    {
        if ($this->skipNextIteration) {
            $this->skipNextIteration = false;
            return;
        }

        next($this->data);
    }

    public function rewind(): void
    {
        $this->skipNextIteration = false;
        reset($this->data);
    }

    public function valid(): bool
    {
        return $this->key() !== null;
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->__isset($offset);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->__get($offset);
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->__set($offset, $value);
    }

    public function offsetUnset(mixed $offset): void
    {
        $this->__unset($offset);
    }

    /**
     * Merge another Config with this one.
     *
     * For duplicate keys, the following will be performed:
     * - Nested Configs will be recursively merged.
     * - Items in $merge with INTEGER keys will be appended.
     * - Items in $merge with STRING keys will overwrite current values.
     *
     * @param Config $merge
     * @return self
     */
    public function merge(Config $merge)
    {
        foreach ($merge as $key => $value) {
            if (array_key_exists($key, $this->data)) {
                if (is_int($key)) {
                    $this->data[] = $value;
                } elseif ($value instanceof self && $this->data[$key] instanceof self) {
                    $this->data[$key]->merge($value);
                } else {
                    if ($value instanceof self) {
                        $this->data[$key] = new static($value->toArray(), $this->allowModifications);
                    } else {
                        $this->data[$key] = $value;
                    }
                }
            } else {
                if ($value instanceof self) {
                    $this->data[$key] = new static($value->toArray(), $this->allowModifications);
                } else {
                    $this->data[$key] = $value;
                }
            }
        }

        return $this;
    }

    /**
     * Prevent any more modifications being made to this instance.
     *
     * @return void
     */
    public function setReadOnly()
    {
        $this->allowModifications = false;

        foreach ($this->data as $value) {
            if ($value instanceof self) {
                $value->setReadOnly();
            }
        }
    }

    /**
     * Returns whether this Config object is read only or not.
     *
     * @return bool
     */
    public function isReadOnly()
    {
        return !$this->allowModifications;
    }

    /**
     * @param string $filename
     * @param string $section
     * @return Config
     */
    public function readIni($filename, $section = 'production')
    {
        $reader = new ConfigIniReader();
        $reader->setProcessSections(true);
        $reader->setTypedMode(true);
        $reader->setNestSeparator(':');
        $data = $reader->fromFile($filename);
        if (!isset($data['production'])) {
            throw new \Exception("production section not found", 404);
        }
        $this->sections = $data;

        $reader->setNestSeparator('.');
        if ($section !== 'production') {
            $stage = $reader->fromString($this->stageSection($section));
        } else {
            $out = [];
            foreach ($data['production'] as $key => $value) {
                $out[] = $key . '=' . $this->toIniValue($value);
            }
            $data = implode(chr(10), $out);
            $stage = $reader->fromString($data);
        }
        $data = new static($stage, true);
        return $data;
    }

    /**
     * получаем список всех секций
     * @param $filename
     * @return array
     */
    public function getExtends($filename)
    {
        $reader = new ConfigIniReader();
        $reader->setProcessSections(true);
        $reader->setNestSeparator(':');
        $sections = array_keys($reader->fromFile($filename));
        $res = [];
        foreach ($sections as $section) {
            if ($section !== 'production') {
                $res[] = trim($section);
            }
        }
        return $res;
    }

    private function stageSection($section)
    {
        if (!isset($this->sections['production'])) {
            throw new \Exception("production section not found", 404);
        }
        $prod = $this->sections['production'];
        foreach ($this->sections as $key => $item) {
            if (!$item || $section !== trim($key)) continue;
            $stage = trim(key($item));
            $origin = current($item);
            if ($stage == 'production') { //staging production section
                $this->sections[$section] = array_merge($prod, current($item));
                break;
            }

            $nest = $this->stageNested($stage);
            $this->sections[$section] = array_merge($prod, $nest, $origin);
        }

        $data = $this->sections[$section] ?? [];
        $out  = [];

        foreach ($data as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $out[] = $key . '=' . $this->toIniValue($value);
            }
        }
        $data = implode(chr(10), $out);
        $this->sections = [];
        return $data;
    }

    /**
     * Serialize a value for INI parser preserving its type.
     *
     * @param mixed $value
     * @return string
     */
    private function toIniValue($value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        return '"' . str_replace('"', '\"', (string) $value) . '"';
    }

    private function stageNested($stage): array
    {
        foreach ($this->sections as $section => $item) {
            if ($stage !== trim($section)) continue;
            $stage = trim(key($item));
            if ($stage == 'production') { //staging production section
                return current($item);
            }
            return array_merge(current($item), $this->stageNested($stage));
        }
        return [];
    }

    public function getData()
    {
        return $this;
    }
}


