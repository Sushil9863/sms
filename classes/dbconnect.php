<?php
class DatabaseConnection {
    private $conn;  // Use consistent property name

    public function __construct() {
        $this->connect();
    }

    private function connect() {
        require '../partials/dbconnect.php'; // Database configuration
        $this->conn = new mysqli($servername, $username, $password, $dbname);
        
        if ($this->conn->connect_error) {
            die("Connection failed: " . $this->conn->connect_error);
        }
    }

    public function getConnection() {
        return $this->conn;
    }

    public function prepare($query) {
        return $this->conn->prepare($query);
    }

    public function close() {
        $this->conn->close();
    }

    public function begin_transaction() {
        if ($this->conn === null) {
            $this->connect(); // Reconnect if needed
        }
        return $this->conn->begin_transaction();
    }
    
    public function commit() {
        if ($this->conn === null) {
            throw new Exception("No active database connection");
        }
        return $this->conn->commit();
    }
    
    public function rollback() {
        if ($this->conn === null) {
            throw new Exception("No active database connection");
        }
        return $this->conn->rollback();
    }
}
?>