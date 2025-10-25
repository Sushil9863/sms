<?php
class SchoolClass {
    private $db;
    private $school_id;

    public function __construct(DatabaseConnection $db, $school_id) {
        $this->db = $db;
        $this->school_id = $school_id;
    }

    public function getAllClasses() {
        $conn = $this->db->getConnection();
        $stmt = $conn->prepare("SELECT id, grade, section FROM classes WHERE school_id = ? ORDER BY grade ASC");
        $stmt->bind_param("i", $this->school_id);
        $stmt->execute();
        return $stmt->get_result();
    }
}
?>