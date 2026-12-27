<?php
require_once __DIR__ . '/../vendor/autoload.php';
use Medoo\Medoo;
class DatabaseService
{
    private static $instance = null;
    private $medoo;
    private function __construct()
    {
        require_once is_file(__DIR__ . '/../../core/database/ShinedeDatabase.php')
            ? __DIR__ . '/../../core/database/ShinedeDatabase.php'
            : __DIR__ . '/../../Module-ShinedeCore-PHP/database/ShinedeDatabase.php';
        $pdo = ShinedeDatabase::connect('auth', $_ENV);
        $this->medoo = new Medoo(['type' => $pdo->getAttribute(PDO::ATTR_DRIVER_NAME), 'pdo' => $pdo]);
    }

    public static function getInstance(): Medoo
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance->medoo;
    }
}