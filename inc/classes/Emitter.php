<?php
namespace Core2;
require_once 'Db.php';

/**
 * Class Emitter
 * @package Core2
 */
class Emitter extends Db {

    private $subscribers = [];

    /**
     * Emitter constructor.
     */
    public function __construct() {
        parent::__construct();
        $this->module = 'admin';
        try {
            $mods = $this->db->fetchPairs("SELECT m_id, module_id FROM core_modules WHERE visible='Y'");
        } catch (\Zend_Db_Statement_Exception $e) {
            Registry::set("db|admin", null);
            $mods = $this->db->fetchPairs("SELECT m_id, module_id FROM core_modules WHERE visible='Y'");
        }
        foreach ($mods as $id => $mod) {
            $modController = "Mod" . ucfirst($mod) . "Controller";

            $location = $this->getModuleLocation($mod);

            $controller_path = $location . "/" . $modController . ".php";

            if (file_exists($controller_path)) {
                $autoload = $location . "/vendor/autoload.php";
                if (file_exists($autoload)) {
                    require_once $autoload;
                }
                require_once $controller_path;
                $iface = class_implements($modController);

                if ( ! in_array('Subscribe', class_implements($modController))) continue;
                $this->subscribers[$mod] = new $modController();
            }
        }
    }


    /**
     * ищет событие у подписчиков
     * @param string $module
     * @param string $event_name
     * @param $data
     * @return array результат от всех подписчиков
     * @throws \Zend_Exception
     * @throws \Exception
     */
    public function sync($module, $event_name, $data): array {

        $out  = [];
        foreach ($this->subscribers as $mod => $controller) {
            //TODO запустить паралельно
            $res = $controller->listen($module, $event_name, $data);
            if ($res) $out[$mod] = $res;
        }
//        $this->log->info(is_array($data) ? json_encode($data) : $data, ['module' => $module, 'event' => $event_name]);
        return $out;
    }

    public function async($module, $event_name, $data): void {

        $w = $this->workerAdmin->doBackground('Eventer', [
            'context' => $module,
            'event' => $event_name,
            'data' => $data
        ]);
        if (!$w) {
            //fallback и недоступности job ервера
            $this->log->info(is_array($data) ? json_encode($data) : $data, ['module' => $module, 'event' => $event_name]);
            $this->sync($module, $event_name, $data);
        }

    }

}