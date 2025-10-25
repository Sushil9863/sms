<?php
include '../partials/dbconnect.php';

header('Content-Type: application/json');

// Enable error reporting
error_reporting(E_ALL);
ini_set('display_errors', 1);

try {
    $exam_id = (int)($_GET['exam_id'] ?? 0);
    
    if (!$exam_id) {
        throw new Exception('Exam ID is required');
    }

    // Get exam details (including whether it's global)
    $exam = $conn->query("SELECT class_id FROM exams WHERE id = $exam_id")->fetch_assoc();
    if (!$exam) {
        throw new Exception('Exam not found');
    }

    $is_global = is_null($exam['class_id']);

    // Query to get subjects with their marks
    $query = "SELECT 
                s.id AS subject_id,
                s.name,
                es.full_marks,
                es.pass_marks
              FROM subjects s
              JOIN exam_subjects es ON s.id = es.subject_id
              WHERE es.exam_id = $exam_id";

    // For global exams, we need to group by subject name to avoid duplicates
    if ($is_global) {
        $query = "SELECT 
                    MIN(s.id) AS subject_id,
                    s.name,
                    MAX(es.full_marks) AS full_marks,
                    MAX(es.pass_marks) AS pass_marks
                  FROM subjects s
                  JOIN exam_subjects es ON s.id = es.subject_id
                  WHERE es.exam_id = $exam_id
                  GROUP BY s.name";
    }

    $result = $conn->query($query);
    if (!$result) {
        throw new Exception('Failed to fetch subjects: ' . $conn->error);
    }

    $subjects = [];
    while ($row = $result->fetch_assoc()) {
        $subjects[] = [
            'subject_id' => (int)$row['subject_id'],
            'name' => $row['name'],
            'full_marks' => (int)$row['full_marks'],
            'pass_marks' => (int)$row['pass_marks']
        ];
    }

    echo json_encode([
        'success' => true,
        'data' => $subjects,
        'is_global' => $is_global
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}