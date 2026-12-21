<?php
declare(strict_types=1);

namespace Core2;

require_once "Cache.php";
require_once "Log.php";
require_once "WorkerClient.php";
require_once "Fact.php";
require_once "Core_Db_Adapter_Pdo_Mysql.php";

use Laminas\Cache\Storage;
use Laminas\Session\Container as SessionContainer;
use Core2\Config as CoreConfig;
use Exception;

/**
 * Class Db
 * @property \Zend_Db_Adapter_Abstract $db
 * @property Cache                     $cache
 * @property I18n                      $translate
 * @property Log                       $log
 * @property Fact                      $fact
 * @property \CoreController           $modAdmin
 * @property Model\Session             $dataSession
 * @property CoreConfig             $core_config
 * @property WorkerClient              $workerAdmin
 */
class Db
{
    /**
     * @var CoreConfig
     */
    protected $config;
    protected $module;

    /**
     * @var CoreConfig
     */
    private $_core_config;

    private $_locations = [];
    private string $schemaName = "public";

    /**
     * Db constructor.
     * @param null $config
     */
    public function __construct($config = null)
    {
        $reg = Registry::getInstance();
        if (is_null($config)) {
            $this->config = $reg->get("config");
        } else {
            $this->config = $config;
        }
        $child_class_name = get_class($this);
//        echo "<PRE>";print_r($child_class_name);echo "</PRE>";die;

        if (
            $child_class_name == "CoreController" ||
            $child_class_name == "Db"
        ) {
            $mod_name = "admin";
        } else {
            $mod_name = preg_match(
                '~^Mod[A-z0-9_]+(Controller|Worker|Cli|Api)$~',
                $child_class_name,
                $matches,
            )
                ? substr($child_class_name, 3, -strlen($matches[1]))
                : "";
        }
        if ($mod_name) {
            $this->module = strtolower($mod_name);
        } else {
            $context = $reg->isRegistered("context")
                ? $reg->get("context")
                : ["admin"];
            $this->module = !empty($context[0]) ? $context[0] : "";
        }
    }

    /**
     * @param string $k
     * @return mixed|CoreConfig|\Zend_Db_Adapter_Abstract|Log
     * @throws \Zend_Exception
     * @throws \Exception
     */
    public function __get($k)
    {
        $reg = Registry::getInstance();
        $module = $this->module;

        $k_module = $k . "|" . $module;

        if ($k == "core_config") {
            if (!$this->_core_config) {
                $this->_core_config = $reg->get("core_config");
            }
            return $this->_core_config;
        }
        if ($k === "db2") { //slave connection
            if ($module !== "admin") {
                if ($reg->isRegistered($k_module)) {
                    return $reg->get($k_module);
                }
                $module_config = $this->getModuleConfig($module);

                if ($module_config && $module_config->database2) {
                    // у этого модуля собственный адаптер
                    $db = $this->establishConnection($module_config->database2);
                    $reg->set($k_module, $db);
                    return $db;
                }
            }
            if (!$reg->isRegistered("db2")) {
                $db = $this->establishConnection($this->config->database2);
                $reg->set("db2", $db);
            }
            return $reg->get("db2");
        }
        if ($k === "db") {
            //            if ($reg->isRegistered('invoker')) {
            //                $k_module = $k . "|" . $reg->get('invoker');
            //            }
            if (!$reg->isRegistered("db|admin")) {
                //подключение к базе по умолчанию (выполняется 1 раз)

                $db = $this->establishConnection($this->config->database);
                \Zend_Db_Table::setDefaultAdapter($db);
                $reg->set("db|admin", $db);
            }

            if (!$reg->isRegistered($k_module)) {
                if (!$this->config) {
                    $this->config = $reg->get("config");
                }
                if (!$this->_core_config) {
                    $this->_core_config = $reg->get("core_config");
                }

                if ($module !== "admin") {
                    $module_config = $this->getModuleConfig($module);

                    if ($module_config && $module_config->database) {
                        // у этого модуля собственный адаптер, сразу возвращаем его подключение
                        $db = $this->establishConnection($module_config->database);
                        $reg->set($k_module, $db);
                        return $db;
                    } else {
                        $reg->set($k_module, "db"); //храним в реестре только указание, что $k_module будет использовать подключение по умолчанию
                    }
                }
            }

            $db = $reg->get($k_module);
            if ($db === "db") { //у модуля нет своего адаптера
                $k_module = "db|admin";
                $db = $reg->get($k_module);
            }
            if (!$db || !$db->isConnected()) {
                //соединение разорвалось в процессе работы скрипта
                if ($module !== "admin") {
                    $module_config = $this->getModuleConfig($module);
                    if ($module_config && $module_config->database) {
                        // у этого модуля собственный адаптер
                        $db = $this->establishConnection($module_config->database);
                        $reg->set($k_module, $db);
                        return $db;
                    }
                }
                $db = $this->establishConnection($this->config->database);
                \Zend_Db_Table::setDefaultAdapter($db);
                $reg->set("db|admin", $db);
            }
            return $db;
        }
        // Получение указанного кэша
        if ($k == "cache") {
            //$k = $k . '|';
            if (!$reg->isRegistered($k)) {
                if (!$this->_core_config) {
                    $this->_core_config = $reg->get("core_config");
                }
                $options = $this->_core_config->cache->options
                    ? $this->_core_config->cache->options->toArray()
                    : [];
                $adapter_name = !empty($this->_core_config->cache->adapter)
                    ? $this->_core_config->cache->adapter
                    : "Filesystem";
                if (isset($this->config->cache->adapter)) {
                    $adapter_name = $this->config->cache->adapter;
                    $options = $this->config->cache->options->toArray();
                } else {
                    //DEPRECATED
                    if (
                        $adapter_name == "Filesystem" &&
                        !empty($this->config->cache)
                    ) {
                        //если кеш задан в основном конфиге
                        $options["cache_dir"] = $this->config->cache;
                    }
                }
                $options["namespace"] = "Core2";
                //$container = null; // can be any configured PSR-11 container
                //$sf = $container->get(StorageAdapterFactoryInterface::class);
                if ($adapter_name == "Filesystem") {
                    //                    $options['cache_file_perm'] = 0644;    // Права доступа к файлам кэша
                    //                    $options['dir_perm'] = 0755;          // Права доступа к директориям
                    //                    $options['key_pattern'] = '/^[a-z0-9_]+$/i'; // Регулярное выражение для проверки ключей
                    //                    $options['namespace'] = 'Core2';      // Префикс для ключей кэша
                    //                    $options['ttl'] = 3600;              // Время жизни кэша (1 час)
                    //                    $options['no_caching'] = false;       // Отключить кэширование (для отладки)
                    //                    $options['read_control'] = true;      // Включить контроль чтения
                    //                    $options['read_control_type'] = 'crc32'; // Тип контрольной суммы
                    //                    $options['logging'] = false;          // Включить логирование
                    //                    $options['logger'] = null;            // Объект логгера

                    $options = new Storage\Adapter\FilesystemOptions($options);
                    $adapter = new Storage\Adapter\Filesystem($options);
                }
                if ($adapter_name == "Redis") {
                    unset($options["cache_dir"]);
                    $options = new Storage\Adapter\RedisOptions($options);
                    if (
                        !empty(
                            $this->_core_config->cache->options->server
                                ->password
                        )
                    ) {
                        $options->setPassword(
                            $this->_core_config->cache->options->server
                                ->password,
                        );
                    }
                    $options->setDatabase(0);
                    $options->setNamespace($_SERVER["SERVER_NAME"] . ":Core2")
                        ->setTtl(
                            $this->_core_config->cache->options->ttl ?? 172800,
                        );
                    $adapter = new Storage\Adapter\Redis($options);
                }
                $adapter->addPlugin(new Storage\Plugin\Serializer(
                    new \Laminas\Serializer\AdapterPluginManager(new \Laminas\ServiceManager\ServiceManager())
                ));
                $plugin = new Storage\Plugin\ExceptionHandler();
                $plugin->getOptions()->setThrowExceptions(false);
                $adapter->addPlugin($plugin);

                $v = new Cache($adapter);
                $reg->set($k, $v);
            } else {
                $v = $reg->get($k);
            }
            return $v;
        } elseif ($k == "translate") {
            // Получение экземпляра переводчика
            return $reg->get($k);
        } elseif ($k == "log") {
            // Получение экземпляра логера
            $k = $k . "|";
            if (!$reg->isRegistered($k)) {
                $v = new Log();
                $reg->set($k, $v);
            } else {
                $v = $reg->get($k);
            }
            return $v;
        }
        // Получение экземпляра воркера
        elseif (strpos($k, "worker") === 0) {
            if (!$reg->isRegistered("worker|")) {
                $v = new WorkerClient();
                $reg->set("worker|", $v);
            } else {
                $v = $reg->get("worker|");
            }

            $module = substr($k, 6);

            if ($module == "Admin") {
                $v->setModule($module);
                $v->setLocation(DOC_ROOT . "core2/mod/admin");
            } elseif ($this->isModuleActive($module)) {
                $v->setModule($module);
                $v->setLocation($this->getModuleLocation($module));
            } else {
                return new \stdObject();
            }

            return $v;
        }
        // Получение экземпляра модели текущего модуля
        elseif (strpos($k, "data") === 0) {

            if ($reg->isRegistered($k) && $reg->get($k) && $reg->get($k)?->getAdapter()?->isConnected()) {
                $v = $reg->get($k);
            } else {
                $model = substr($k, 4);
                $location =
                    $module == "admin"
                        ? __DIR__ . "/../../mod/admin"
                        : $this->getModuleLocation($module);

                $r = new \ReflectionClass(get_called_class());
                $classLoc = $r->getFileName();
                $classPath = strstr($classLoc, "/mod/");
                if ($classPath &&
                    strpos($classPath, dirname(strstr($location, "/mod/"))) !== 0
                ) {
                    //происходит если модель вызывается из метода, который был вызван из другого модуля
                    $classPath = substr($classPath, 5);
                    $module = substr($classPath, 0, strpos($classPath, "/"));
                    $location = $this->getModuleLocation($module);
                }
                if (!file_exists($location . "/Model/$model.php")) {
                    throw new Exception(
                        $this->translate->tr("Модель $model не найдена."),
                    );
                }
                require_once $location . "/Model/$model.php";
                $db = $this->db; ////FIXME грязный хак для того чтобы сработал сеттер базы данных. Потому что иногда его здесь еще нет, а для инициализаци модели используется адаптер базы данных по умолчанию
                if ($module == "admin") {
                    $model = "\Core2\Model\\$model";
                }
                //                else {
                //                    $module_config = $this->getModuleConfig($module);
                //                    if ($module_config && $module_config->database) {
                //                        $db = $this->getConnection($module_config->database);
                //                    }
                //                }
                $v = new $model($db);
                $reg->set($k, $v);
            }
            return $v;
        }
        // Получение экземпляра регистратора фактов
        elseif ($k == "fact") {
            $k = $k . "|";
            if (!$reg->isRegistered($k)) {
                $v = new Fact();
                $reg->set($k, $v);
            } else {
                $v = $reg->get($k);
            }
            return $v;
        }
        return null;
    }

    /**
     * @param CoreConfig $database
     * @return \Zend_Db_Adapter_Abstract
     */
    private function establishConnection(CoreConfig $database): \Zend_Db_Adapter_Abstract
    {
        $db = null;
        try {
            $db = $this->getConnection($database);

            //переопределяем config для нового подключения к базе
            if ($this->config->database !== $database) {
                $conf = $this->config->toArray();
                $conf["database"] = $database->toArray();
                $this->config = (new CoreConfig($conf))->getData();
            }

            if ($database->adapter === "Pdo_Mysql") {
                if ($this->config->system->timezone) {
                    $db->query(
                        "SET time_zone = '{$this->config->system->timezone}'",
                    );
                }

                if ($database->sql_mode) {
                    $db->query("SET SESSION sql_mode = ?", $database->sql_mode);
                }

                //set profiler
                if (
                    $this->_core_config &&
                    $this->_core_config->profile &&
                    $this->_core_config->profile->on
                ) {
                    $db->query("set profiling=1");
                    $db->query("set profiling_history_size = 100");
                }
            } elseif ($database->adapter === "Pdo_Pgsql") {
                $db->query("SET search_path TO $this->schemaName");
            }
        } catch (\Zend_Db_Adapter_Exception $e) {
            Error::catchDbException($e);
        } catch (\Zend_Exception $e) {
            Error::catchZendException($e);
        } catch (\Exception $e) {
            Error::Exception($e->getMessage(), $e->getCode());
        }
        return $db;
    }

    /**
     * получаем соединение с базой данных
     *
     * @param CoreConfig $database
     * @return \Zend_Db_Adapter_Abstract
     * @throws \Zend_Db_Exception
     */
    protected function getConnection(CoreConfig $database): \Zend_Db_Adapter_Abstract {
        $params = $database->params->toArray();
        if ($database->adapter === "Pdo_Mysql") {
            $params["adapterNamespace"] = "Core_Db_Adapter";
            require_once "Core_Db_Adapter_Pdo_Mysql.php";
            $this->schemaName = $params["dbname"] ?? "";
        } elseif ($database->adapter === "Pdo_Pgsql") {
            $params["adapterNamespace"] = "Zend_Db_Adapter";
            $params["dbname"] = $params["pgname"] ?? "postgres";
            $this->schemaName = $params["dbname"];
        }
        Registry::set("dbschema", $this->schemaName);
        $db = \Zend_Db::factory($database->adapter, $params);
        $db->getConnection();
        return $db;
    }

    /**
     * получаем имя схемы базы данных
     * для Mysql это тоже самое что имя базы данных
     *
     * @return string
     */
    protected function getDbSchema()
    {
        return $this->schemaName;
    }

    /**
     * Установка соединения с произвольной базой MySQL
     * @param string $dbname
     * @param string $username
     * @param string $password
     * @param string $host
     * @param string $charset
     * @param string $adapter
     *
     * @return \Zend_Db_Adapter_Abstract|bool
     */
    public function newConnector(
        $dbname,
        $username,
        $password,
        $host = "localhost",
        $charset = "utf8",
        $adapter = "Pdo_Mysql",
        $adapterNamespace = "Core_Db_Adapter",
    ) {
        $host = explode(":", $host);
        $temp = [
            "host" => $host[0],
            "port" => isset($host[1]) ? $host[1] : 3306,
            "username" => $username,
            "password" => $password,
            "dbname" => $dbname,
            "charset" => $charset,
            "adapterNamespace" => $adapterNamespace,
        ];
        try {
            $db = \Zend_Db::factory($adapter, $temp);
            $db->getConnection();
            return $db;
        } catch (\Zend_Db_Adapter_Exception $e) {
            Error::catchDbException($e);
        } catch (\Zend_Exception $e) {
            Error::catchZendException($e);
        }

        return false;
    }

    /**
     * @param string $resId
     * @return array
     */
    public function getModuleName(string $resId): array
    {
        $module_id = explode("_", $resId);
        $module = $this->getModule($module_id[0]);
        if (!$module) {
            return [];
        }

        $data = [$module["m_name"]];
        if (!empty($module_id[1])) {
            if (
                !isset($module["submodules"]) ||
                !isset($module["submodules"][$module_id[1]])
            ) {
                return [];
            } //модуль есть а субмодуля нет

            $data[] = $module["submodules"][$module_id[1]]["sm_name"];
        }
        return $data;
    }

    /**
     * @param string $expired
     * @throws \Zend_Db_Table_Exception
     */
    public function closeSession($expired = "N"): void
    {
        $auth = new SessionContainer("Auth");

        if ($auth && $auth->ID && $auth->LIVEID) {
            require_once __DIR__ . '/SessionStore.php';

            try {
                (new SessionStore())->update((int)$auth->LIVEID, [
                    'logout_time'   => date('Y-m-d H:i:s'),
                    'last_activity' => date('Y-m-d H:i:s'),
                    'is_expired_sw' => $expired === 'Y' ? 'Y' : 'N',
                ]);
            } catch (\Throwable $e) {
                // выход из системы не должен зависеть от буфера
            }

            try {
                $row = $this->dataSession->find($auth->LIVEID)->current();

                if ($row) {
                    $row->logout_time = new \Zend_Db_Expr("NOW()");
                    $row->is_expired_sw = $expired;
                    $row->save();
                }
            } catch (\Throwable $e) {
                // БД может быть недоступна — данные останутся в буфере
            }
        }

        $auth->getManager()->destroy();
    }

    /**
     * Логирование активности простых пользователей
     * @param array $exclude исключения адресов
     * @throws \Exception
     */
    public function logActivity($exclude = []): void
    {
        $auth = Registry::get("auth");

        if ($auth->ID && $auth->ID > 0) {
            if ($exclude && in_array($_SERVER["QUERY_STRING"], $exclude)) {
                return;
            }

            $data = [
                "ip" => $_SERVER["REMOTE_ADDR"],
                "request_method" => $_SERVER["REQUEST_METHOD"],
                "remote_port" => $_SERVER["REMOTE_PORT"],
                "query" => $_SERVER["QUERY_STRING"],
                "user_id" => $auth->ID,
            ];

            // обновление записи о последней активности
            if ($auth->LIVEID) {
                // у юзера есть сессия
                $data["sid"] = $auth->getManager()->getId();

                require_once __DIR__ . '/SessionStore.php';

                try {
                    (new SessionStore())->touch((int)$auth->LIVEID);
                } catch (\Throwable $e) {
                    // буфер недоступен — не критично
                }
            } else {
                // сессии нет, авторизовывается каждый запрос
                $data["sid"] = ""; //TODO сохранить метод авторизации
            }

            // запись данных запроса в лог
            $w = $this->workerAdmin->doBackground("Logger", [
                "user_id" => $data["user_id"],
                "sid" => $data["sid"],
            ]);
            if ($w) {
                return;
            }

            if (
                isset($this->config->log) &&
                $this->config->log &&
                isset($this->config->log->access->writer) &&
                $this->config->log->access->writer == "file"
            ) {
                if (!$this->config->log->access->file) {
                    throw new Exception(
                        $this->translate->tr("Не задан файл журнала запросов"),
                    );
                }

                $log = new Log("access");
                $log->access($auth->NAME, $data["sid"]);
            } else {
                $this->db->insert("core_log", $data);
            }
        }
    }

    /**
     * @param string $code
     * @return string
     */
    public function getSetting($code)
    {
        $this->getAllSettings();
        return isset(Registry::get("_settings")[$code])
            ? Registry::get("_settings")[$code]["value"]
            : false;
    }

    /**
     * @param string $code
     * @return string
     */
    public function getCustomSetting($code)
    {
        $this->getAllSettings();
        $sett = Registry::get("_settings");
        if (isset($sett[$code]) && $sett[$code]["is_custom_sw"] == "Y") {
            return $sett[$code]["value"];
        }
        return false;
    }

    /**
     * @param string $code
     * @return string
     */
    public function getPersonalSetting($code)
    {
        $this->getAllSettings();
        $sett = Registry::get("_settings");
        if (isset($sett[$code]) && $sett[$code]["is_personal_sw"] == "Y") {
            return $sett[$code]["value"];
        }
        return false;
    }

    /**
     * Получаем список значений справочника
     *
     * @param string $global_id - глобальный идентификатор справочника
     * @param bool $active - только активные записи
     * @return array
     */
    public function getEnumList($global_id, $active = true)
    {
        $res = $this->modAdmin->dataEnum->getEnum($global_id);
        $data = [];
        foreach ($res as $id => $value) {
            if ($active && $value["is_active_sw"] !== "Y") {
                continue;
            }
            $data[$id] = $value;
        }
        return $data;
    }

    /**
     * Формирует пару ключ=>значение
     *
     * @param string $global_id - глобальный идентификатор справочника
     * @param bool $name_as_id - использовать имя в качестве значения списка
     * @param bool $empty_first - добавлять пустое значение вначале списка
     * @param bool $active - только активные записи
     * @return array
     */
    public function getEnumDropdown(
        $global_id,
        $name_as_id = false,
        $empty_first = false,
        $active = true,
    ) {
        $res = $this->modAdmin->dataEnum->getEnum($global_id);
        $data = [];
        foreach ($res as $id => $value) {
            if ($active && $value["is_active_sw"] !== "Y") {
                continue;
            }

            if ($name_as_id) {
                $data[$value["value"]] = $value["value"];
            } else {
                $data[$id] = $value["value"];
            }
        }
        if ($empty_first) {
            $data = ["" => ""] + $data;
        }
        return $data;
    }

    /**
     * Получает значение справочника по первичному ключу
     *
     * @param int $id
     * @return string
     */
    public function getEnumValueById($id)
    {
        $db = "db";
        if (!empty($this->config->database2)) {
            $db = "db2";
        }
        $res = $this->$db->fetchOne(
            "SELECT name FROM core_enum WHERE id = ?",
            $id,
        );
        return $res;
    }

    /**
     * Получаем структуру конкретного справочника или его значения
     * @param int $id
     * @return array
     */
    public function getEnumById($id)
    {
        $db = "db";
        if (!empty($this->config->database2)) {
            $db = "db2";
        }
        $enum = $this->$db->fetchRow(
            "
            SELECT id,
                   name,
                   custom_field,
                   is_default_sw
			FROM core_enum
			WHERE is_active_sw = 'Y'
			  AND id = ?
        ",
            $id,
        );

        if ($enum && $enum["custom_field"]) {
            $custom_fields = [];
            $custom_fields_explode = explode(":::", $enum["custom_field"]);

            foreach ($custom_fields_explode as $fields) {
                $fields = explode("::", $fields);
                if (isset($fields[0]) && isset($fields[1])) {
                    $custom_fields[$fields[0]] = $fields[1];
                }
            }

            $enum["custom_field"] = $custom_fields;
        }

        return $enum;
    }


    /**
     * Активна ли учетка юзера
     * @param int $id
     * @return bool|string
     */
    final public function isUserActive($id)
    {
        if ($id === -1) {
            return true;
        }
        $db = "db";
        if (!empty($this->config->database2)) {
            $db = "db2";
        }
        return $this->$db->fetchOne(
            "SELECT 1 FROM core_users WHERE u_id=? AND visible='Y'",
            $id,
        );
    }

    /**
     * Проверка активности модуля
     * @param string $module_id
     * @return string
     */
    final public function isModuleActive(string $module_id): bool
    {
        $id = explode("_", strtolower($module_id));
        $mod = $this->getModule($id[0]);
        if (!$mod || $mod["visible"] !== "Y") {
            return false;
        }
        if (!empty($id[1])) {
            if (
                empty($mod["submodules"][$id[1]]) ||
                $mod["submodules"][$id[1]]["visible"] !== "Y"
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Получаем информацию о субмодуле
     * @param string $submodule_id
     * @return array|false
     */
    final public function getSubModule(string $submodule_id): array
    {
        $this->getAllModules();
        $id = explode("_", $submodule_id);
        $_mods = Registry::get("_modules");

        if (
            empty($id[1]) ||
            empty($_mods[$id[0]]) ||
            empty($_mods[$id[0]]["submodules"][$id[1]])
        ) {
            return [];
        }

        $submodule = $_mods[$id[0]]["submodules"][$id[1]];

        return [
            "m_id" => $_mods[$id[0]]["m_id"],
            "m_name" => $_mods[$id[0]]["m_name"],
            "sm_path" => $submodule["sm_path"],
            "sm_name" => $submodule["sm_name"],
            "visible" => $submodule["visible"],
            "module_id" => $id[0],
            "is_system" => $_mods[$id[0]]["is_system"],
            "sm_id" => $id[1],
        ];
    }

    /**
     * Проверяем, установлен ли модуль
     * @param string $module_id
     * @return array
     */
    final public function isModuleInstalled($module_id): array
    {
        $this->getAllModules();
        $module_id = trim(strtolower($module_id));
        if (!Registry::isRegistered("_modules")) {
            return [];
        }
        $is = isset(Registry::get("_modules")[$module_id])
            ? Registry::get("_modules")[$module_id]
            : [];
        return $is;
    }

    /**
     * Возврат абсолютного пути до директории в которой находится модуль
     *
     * @param string $module_id
     * @return mixed
     * @throws \Exception
     */
    final public function getModuleLocation($module_id)
    {
        $module_id = strtolower($module_id);
        $this->getAllModules();
        if (!Registry::isRegistered("_modules")) {
            return false;
        }
        $mod = Registry::get("_modules")[$module_id] ?? null;
        if (!$mod) {
            return false;
        }
        if ($mod["is_system"] === "Y") {
            $location = __DIR__ . "/../../mod/{$module_id}/v{$mod["version"]}";
        } else {
            $location = DOC_ROOT . "mod/{$module_id}/v{$mod["version"]}";
        }
        return $location;
        //return DOC_ROOT . $this->getModuleLoc($module_id);
    }

    /**
     * возврат версии модуля
     * @param string $module_id
     * @return string
     */
    final public function getModuleVersion($module_id)
    {
        $this->getAllModules();
        if (!Registry::isRegistered("_modules")) {
            return "";
        }
        $version = isset(Registry::get("_modules")[$module_id])
            ? Registry::get("_modules")[$module_id]["version"]
            : "";
        return $version;
    }

    /**
     * Получение абсолютного адреса папки модуля
     * @param  string $module_id
     * @return string
     * @throws \Exception
     */
    final public function getModuleSrc($module_id)
    {
        $loc = $this->getModuleLoc($module_id);
        return DOC_PATH . $loc;
    }

    /**
     * Получение относительного адреса папки модуля
     *
     * @param $module_id
     *
     * @return false|mixed|string
     * @throws \Exception
     */
    final public function getModuleLoc($module_id)
    {
        $module_id = trim(strtolower($module_id));
        if (!$module_id) {
            throw new \Exception(
                $this->translate->tr("Не определен идентификатор модуля."),
            );
        }
        if (!empty($this->_locations[$module_id])) {
            return $this->_locations[$module_id];
        }

        $module = $this->isModuleInstalled($module_id);

        if (!isset($module["location"])) {
            if ($module_id === "admin") {
                $loc = "core2/mod/admin";
            } else {
                if (!$module) {
                    throw new \Exception(
                        $this->translate->tr("Модуль не существует") .
                            ": " .
                            $module_id,
                        404,
                    );
                }
                if ($module["is_system"] === "Y") {
                    $loc = "core2/mod/{$module_id}/v{$module["version"]}";
                } else {
                    $loc = "mod/{$module_id}/v{$module["version"]}";
                    if (!is_dir(DOC_ROOT . $loc)) {
                        $loc = "mod/{$module_id}";
                    }
                }
            }
            $_mods = Registry::get("_modules");
            $_mods[$module_id]["location"] = $loc;
            Registry::set("_modules", $_mods);
        } else {
            $loc = $module["location"];
        }
        $this->_locations[$module_id] = $loc;
        return $loc;
    }

    /**
     * @param string $module_id
     */
    final public function getModule(string $module_id): array
    {
        $this->getAllModules();
        return !empty(Registry::get("_modules")[$module_id])
            ? Registry::get("_modules")[$module_id]
            : [];
    }

    /**
     * Получаем экземпляр логера
     * @param string $name
     * @return Log
     * @throws \Exception
     */
    final public function log($name = "core2")
    {
        $log = new Log($name);
        return $log;
    }

    /**
     * Получение конфигурации модуля
     * @param string $name
     * @return false|CoreConfig
     * @throws \Exception
     */
    final protected function getModuleConfig(string $name)
    {
        $module_loc =
            $name == "admin"
                ? __DIR__ . "/../../mod/admin"
                : $this->getModuleLocation($name);
        $conf_file = "{$module_loc}/conf.ini";
        if (is_file($conf_file)) {
            $config = new CoreConfig();
            $section = !empty($_SERVER["SERVER_NAME"])
                ? $_SERVER["SERVER_NAME"]
                : "production";
            $config2 = $config->readIni($conf_file, $section);
            if (!$config2->toArray()) {
                $config2 = $config->readIni($conf_file, "production");
            }
            $conf_d = $module_loc . "conf.ext.ini";
            if (file_exists($conf_d)) {
                $config2->merge($config->readIni($conf_d, $section));
            }
            $config2->setReadOnly();
            return $config2;
        } else {
            return false;
        }
    }

    /**
     * Получение всех включенных настроек системы
     * @return void
     */
    private function getAllSettings(): void
    {
        $reg = Registry::getInstance();

        if ($reg->isRegistered("_settings")) {
            return;
        }

        $key = "all_settings_" . $this->config->database->params->dbname;

        if ($this->cache->hasItem($key)) {
            $settings = $this->cache->getItem($key);
        }

        if (empty($settings)) {
            require_once __DIR__ . "/../../mod/admin/Model/Settings.php";

            $table_settings = new Model\Settings($this->db);
            $settings_rows = $table_settings->fetchAll(
                $table_settings->select()->where("visible = 'Y'"),
            );
            $settings = [];

            foreach ($settings_rows as $settings_row) {
                $settings[$settings_row->code] = [
                    "value" => $settings_row->value,
                    "is_custom_sw" => $settings_row->is_custom_sw,
                    "is_personal_sw" => $settings_row->is_personal_sw,
                ];
            }
            $this->cache->setItem($key, $settings);
        }

        $reg->set("_settings", $settings);
    }

    /**
     * Список всех модулей
     * @return void
     */
    private function getAllModules(): void
    {
        $reg = Registry::getInstance();

        if ($reg->isRegistered("_modules")) {
            return;
        }

        $key2 = "all_modules_" . $this->config->database->params->dbname;

        //if (1==1) {
        if ($this->cache->hasItem($key2)) {
            $data = $this->cache->getItem($key2);
        }

        if (empty($data)) {
            require_once __DIR__ . "/../../mod/admin/Model/Modules.php";
            require_once __DIR__ . "/../../mod/admin/Model/SubModules.php";

            $config = $reg->get("config");
            if (!$config->database) {
                return;
            }

            $db = $this->establishConnection($config->database);

            \Zend_Db_Table::setDefaultAdapter($db);
            $reg->set("db|admin", $db);

            $m = new Model\Modules($db);
            $sm = new Model\SubModules($db);
            $res = $m->fetchAll($m->select()->order("seq"))->toArray();
            $sub = $sm->fetchAll($sm->select()->order("seq"));
            $data = [];

            foreach ($res as $val) {
                unset($val["uninstall"]); //чтоб не смущал
                unset($val["files_hash"]); //чтоб не смущал
                $val["submodules"] = [];

                foreach ($sub as $item2) {
                    if ($item2->m_id == $val["m_id"]) {
                        $val["submodules"][$item2->sm_key] = $item2->toArray();
                    }
                }
                $data[$val["module_id"]] = $val;
            }

            if ($data) {
                $this->cache->setItem($key2, $data);
            }
        }

        $reg->set("_modules", $data);
    }

    /**
     * Порождает событие для модулей, реализующих интерфейс Subscribe
     * @param string $event_name
     * @param array $data
     * @param string $module_override принудительный id модуля-инициатора события
     * @return array
     */
    protected function emit($event_name, $data = [], $module_override = "")
    {
        $module = $module_override ?: $this->module;
        $reg = Registry::getInstance();
        if (!$reg->isRegistered("emitter")) {
            $reg->set("emitter", new Emitter());
        }
        return $reg->get("emitter")->sync($module, $event_name, $data);
    }

    /**
     * Порождает асинхронное событие для модулей, реализующих интерфейс Subscribe
     * @param $event_name
     * @param $data
     * @param $module_override
     * @return void
     */
    protected function emitAsync(
        $event_name,
        $data = [],
        $module_override = "",
    ): void {
        $module = $module_override ?: $this->module;
        $reg = Registry::getInstance();
        if (!$reg->isRegistered("emitter")) {
            $reg->set("emitter", new Emitter());
        }
        $reg->get("emitter")->async($module, $event_name, $data);
    }
}
