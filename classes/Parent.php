<?php
class ParentClass {
    private $db;
    private $school_id;

    public function __construct(DatabaseConnection $db, $school_id) {
        $this->db = $db;
        $this->school_id = $school_id;
    }

    public function getAllParents() {
        $conn = $this->db->getConnection();
        $stmt = $conn->prepare("SELECT id, full_name FROM parents WHERE school_id = ? ORDER BY full_name ASC");
        $stmt->bind_param("i", $this->school_id);
        $stmt->execute();
        return $stmt->get_result();
    }
}
?>