<?php
require_once __DIR__ . '/database.php';

class Database2
{
    private static $cont  = null;
    
    public function __construct()
    {
        exit('Init function is not allowed');
    }
    
    public static function connect()
    {
        // One connection through whole application
        if (null == self::$cont) {
            try {
                $configuracion = Database::configuracionConexion();
                self::$cont = new PDO("mysql:host=".$configuracion['host'].";dbname=".$configuracion['nombre'].";charset=utf8", $configuracion['usuario'], $configuracion['contrasenia']);
            } catch (PDOException $e) {
                die($e->getMessage());
            }
        }
        return self::$cont;
    }
    
    public static function disconnect()
    {
        self::$cont = null;
    }
}
