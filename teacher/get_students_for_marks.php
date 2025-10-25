<?php
header('Content-Type: application/json');
include '../partials/dbconnect.php';

// Check if required parameters are present
if (!isset($_GET['class_id']) || !isset($_GET['exam_id']) || !isset($_GET['subject_id'])) {
    echo json_encode(['success' => false, 'error' => 'Missing required parameters']);
    exit;
}

try {
    $class_id = (int)$_GET['class_id'];
    $exam_id = (int)$_GET['exam_id'];
    $subject_id = (int)$_GET['subject_id'];

    // Get full marks for this exam+subject combination
    $stmt = $conn->prepare("
        SELECT full_marks 
        FROM exam_subjects 
        WHERE exam_id = ? AND subject_id = ?
    ");
    $stmt->bind_param("ii", $exam_id, $subject_id);
    $stmt->execute();
    $fullMarksResult = $stmt->get_result();
    $fullMarks = $fullMarksResult->fetch_assoc()['full_marks'] ?? 100; // Default to 100 if not set

    // Get all students in the class
    $stmt = $conn->prepare("
        SELECT s.id, s.full_name, m.marks
        FROM students s
        LEFT JOIN marks m ON m.student_id = s.id 
            AND m.exam_id = ? 
            AND m.subject_id = ?
        WHERE s.class_id = ?
        ORDER BY s.full_name ASC
    ");
    $stmt->bind_param("iii", $exam_id, $subject_id, $class_id);
    $stmt->execute();
    $result = $stmt->get_result();

    $students = [];
    while ($row = $result->fetch_assoc()) {
        $students[] = [
            'id' => $row['id'],
            'full_name' => $row['full_name'],
            'marks' => $row['marks']
        ];
    }

    echo json_encode([
        'success' => true,
        'full_marks' => $fullMarks,
        'students' => $students
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => 'Database error: ' . $e->getMessage()
    ]);
}