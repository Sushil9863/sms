<?php
include '../partials/dbconnect.php';
require '../vendor/autoload.php';
use Dompdf\Dompdf;
use Dompdf\Options;

class ResultsManager
{
    private $conn;
    private $school_id;
    private $exams = [];
    private $classes = [];
    private $groupedClasses = [];
    private $view_mode = 'marks';
    private $results = [];
    private $subjects = [];
    private $subjectsById = [];
    private $marksInfo = [];
    private $is_teacher = false;
    private $teacher_class_id = null;

    public function __construct($conn)
    {
        $this->conn = $conn;
        $this->school_id = $_SESSION['school_id'] ?? 1;

        // Check if user is a teacher and get their assigned class
        if (isset($_SESSION['user_type']) && $_SESSION['user_type'] === 'teacher') {
            $this->is_teacher = true;
            $this->teacher_class_id = $this->getTeacherClassId($_SESSION['user_id']);
        }

        $this->initializeData();
    }

    private function getTeacherClassId($user_id)
    {
        try {
            // 1. First check if user is a teacher and get their teacher ID
            $teacherQuery = $this->conn->query("
            SELECT id FROM teachers 
            WHERE user_id = $user_id 
            AND school_id = {$this->school_id}
            LIMIT 1
        ");

            if (!$teacherQuery || $teacherQuery->num_rows === 0) {
                error_log("User $user_id is not a teacher or not found in teachers table");
                return null;
            }

            $teacher = $teacherQuery->fetch_assoc();
            $teacher_id = $teacher['id'];

            // 2. Now check if this teacher is assigned as class teacher
            $classQuery = $this->conn->query("
            SELECT id FROM classes 
            WHERE class_teacher_id = $teacher_id 
            AND school_id = {$this->school_id}
            LIMIT 1
        ");

            if (!$classQuery) {
                error_log("Database error in class teacher lookup: " . $this->conn->error);
                return null;
            }

            if ($classQuery->num_rows > 0) {
                $class = $classQuery->fetch_assoc();
                error_log("Teacher $teacher_id is class teacher of class {$class['id']}");
                return $class['id'];
            }

            error_log("Teacher $teacher_id is not assigned as class teacher");
            return null;

        } catch (Exception $e) {
            error_log("Error in getTeacherClassId: " . $e->getMessage());
            return null;
        }
    }

    private function initializeData()
    {
        $this->loadExams();
        $this->loadClasses();
    }

    private function loadExams()
    {
        $examQuery = $this->conn->query("
            SELECT DISTINCT exam_name, id, exam_type 
            FROM exams 
            WHERE school_id = {$this->school_id}
            ORDER BY exam_name
        ");
        while ($row = $examQuery->fetch_assoc()) {
            $this->exams[] = $row;
        }
        // Add virtual Final Exam entry
        array_unshift($this->exams, ['id' => '0', 'exam_name' => 'Final Exam', 'exam_type' => 'Final']);
    }

    private function loadClasses()
    {
        $classQuery = $this->conn->query("
            SELECT id AS class_id, grade, section, class_teacher_id
            FROM classes
            WHERE school_id = {$this->school_id}
            ORDER BY grade, section
        ");
        while ($row = $classQuery->fetch_assoc()) {
            $this->classes[] = $row;
            $grade = $row['grade'];
            if (!isset($this->groupedClasses[$grade])) {
                $this->groupedClasses[$grade] = [
                    'class_id' => $row['class_id'],
                    'grade' => $grade,
                    'sections' => []
                ];
            }
            $this->groupedClasses[$grade]['sections'][] = $row['section'];
        }
    }

    public function handleRequest()
    {
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $this->view_mode = $_GET['view_mode'] ?? 'marks';

            if (isset($_GET['export']) && $_GET['export'] === 'pdf') {
                $this->handlePdfExport();
                exit;
            }

            if (isset($_GET['exam_id']) && isset($_GET['class_id']) && isset($_GET['section'])) {
                $this->processResults(
                    $_GET['exam_id'],
                    intval($_GET['class_id']),
                    $_GET['section']
                );
            }
        }
    }

    private function processResults($exam_id, $class_id, $section)
    {
        // For teachers, only allow access to their assigned class
        if ($this->is_teacher && $class_id != $this->teacher_class_id) {
            $this->results = [];
            return;
        }

        $gradeRow = $this->conn->query("
            SELECT grade FROM classes 
            WHERE id = $class_id AND school_id = {$this->school_id}
        ")->fetch_assoc();

        if (!$gradeRow)
            return;

        $grade = $gradeRow['grade'];
        $classIds = $this->getClassIdsForGrade($grade);

        if (empty($classIds))
            return;

        $classIdList = implode(',', $classIds);
        $sectionFilter = ($section !== 'all') ?
            "AND c.section = '" . $this->conn->real_escape_string($section) . "'" : "";

        $this->initializeStudentResults($classIdList, $sectionFilter);

        if (empty($this->results))
            return;

        if ($exam_id === '0') {
            $this->processFinalExamResults($classIdList);
        } else {
            $this->processSpecificExamResults($exam_id, $classIdList);
        }

        $this->calculateTotalsAndResults();
        $this->sortResults();
    }

    private function getClassIdsForGrade($grade)
    {
        $classIds = [];
        $res = $this->conn->query("
            SELECT id FROM classes 
            WHERE grade = '" . $this->conn->real_escape_string($grade) . "' 
            AND school_id = {$this->school_id}
        ");
        while ($c = $res->fetch_assoc())
            $classIds[] = $c['id'];
        return $classIds;
    }

    private function initializeStudentResults($classIdList, $sectionFilter)
    {
        $studentsRes = $this->conn->query("
            SELECT st.id, st.full_name, c.grade, c.section
            FROM students st
            JOIN classes c ON st.class_id = c.id
            WHERE c.id IN ($classIdList) AND c.school_id = {$this->school_id} $sectionFilter
            ORDER BY st.full_name
        ");

        $studentIds = [];
        while ($st = $studentsRes->fetch_assoc()) {
            $studentIds[] = $st['id'];
            $this->results[$st['id']] = [
                'full_name' => $st['full_name'],
                'grade' => $st['grade'],
                'section' => $st['section'],
                'marks' => [],
                'subject_full' => [],
                'subject_pass' => [],
                'total' => 0,
                'percent' => 0,
                'result' => 'Fail',
                'letter' => 'NG',
                'gpa' => 0.0,
                'exam_count' => []
            ];
        }
        return $studentIds;
    }

    private function processFinalExamResults($classIdList)
    {
        $terminalExams = $this->getTerminalExams();

        if (empty($terminalExams))
            return;

        $this->loadSubjectsForClasses($classIdList);
        $allSubIdsStr = implode(',', array_keys($this->subjectsById));

        $finalFullMarks = [];
        $finalPassMarks = [];

        foreach ($terminalExams as $terminalExamId) {
            $this->loadExamMarksInfo($terminalExamId, $classIdList, $allSubIdsStr, $finalFullMarks, $finalPassMarks);
        }

        foreach ($terminalExams as $terminalExamId) {
            $this->loadExamMarks($terminalExamId, $allSubIdsStr, $finalFullMarks, $finalPassMarks);
        }

        $this->calculateAverages();
    }

    private function getTerminalExams()
    {
        $terminalExams = [];
        $examRes = $this->conn->query("
            SELECT id FROM exams
            WHERE school_id = {$this->school_id}
            AND exam_type = 'Terminal'
        ");
        while ($exam = $examRes->fetch_assoc())
            $terminalExams[] = $exam['id'];
        return $terminalExams;
    }

    private function loadSubjectsForClasses($classIdList)
    {
        $subRes = $this->conn->query("
            SELECT id, name FROM subjects
            WHERE class_id IN ($classIdList)
            ORDER BY name
        ");
        while ($sub = $subRes->fetch_assoc()) {
            $this->subjectsById[$sub['id']] = $sub['name'];
            if (!in_array($sub['name'], $this->subjects))
                $this->subjects[] = $sub['name'];
        }
    }

    private function loadExamMarksInfo($examId, $classIdList, $subjectIdsStr, &$fullMarks, &$passMarks)
    {
        $fullMarksRes = $this->conn->query("
            SELECT subject_id, full_marks, pass_marks
            FROM exam_subjects es
            JOIN subjects s ON es.subject_id = s.id
            WHERE es.exam_id = $examId
            AND s.class_id IN ($classIdList)
            AND subject_id IN ($subjectIdsStr)
        ");
        while ($row = $fullMarksRes->fetch_assoc()) {
            $fullMarks[$row['subject_id']] = floatval($row['full_marks']);
            $passMarks[$row['subject_id']] = floatval($row['pass_marks']);
        }
    }

    private function loadExamMarks($examId, $subjectIdsStr, $fullMarks, $passMarks)
    {
        $studentIds = implode(',', array_keys($this->results));
        $marksRes = $this->conn->query("
            SELECT student_id, subject_id, marks
            FROM marks
            WHERE exam_id = $examId
            AND student_id IN ($studentIds)
            AND subject_id IN ($subjectIdsStr)
        ");
        while ($m = $marksRes->fetch_assoc()) {
            $subjectName = $this->subjectsById[$m['subject_id']] ?? 'Unknown';
            $this->results[$m['student_id']]['marks'][$subjectName] =
                ($this->results[$m['student_id']]['marks'][$subjectName] ?? 0) + (float) $m['marks'];
            $this->results[$m['student_id']]['subject_full'][$subjectName] = $fullMarks[$m['subject_id']] ?? 0;
            $this->results[$m['student_id']]['subject_pass'][$subjectName] = $passMarks[$m['subject_id']] ?? 0;
            $this->results[$m['student_id']]['exam_count'][$subjectName] =
                ($this->results[$m['student_id']]['exam_count'][$subjectName] ?? 0) + 1;
        }
    }

    private function calculateAverages()
    {
        foreach ($this->results as &$st) {
            foreach ($st['marks'] as $subject => &$mark) {
                $count = $st['exam_count'][$subject] ?? 1;
                $mark = $count ? $mark / $count : $mark;
            }
            unset($mark);
        }
        unset($st);
    }

    private function processSpecificExamResults($exam_id, $classIdList)
    {
        $this->loadSubjectsForClasses($classIdList);
        $allSubIdsStr = implode(',', array_keys($this->subjectsById));

        // Full & pass marks
        $res = $this->conn->query("
            SELECT subject_id, full_marks, pass_marks 
            FROM exam_subjects 
            WHERE exam_id = $exam_id AND subject_id IN ($allSubIdsStr)
        ");
        while ($row = $res->fetch_assoc()) {
            $subName = $this->subjectsById[$row['subject_id']] ?? 'Unknown';
            $this->marksInfo[$subName] = [
                'full_marks' => floatval($row['full_marks']),
                'pass_marks' => floatval($row['pass_marks'])
            ];
        }

        // Marks for this exam
        $studentIds = implode(',', array_keys($this->results));
        $marksRes = $this->conn->query("
            SELECT student_id, subject_id, marks 
            FROM marks
            WHERE exam_id = $exam_id AND student_id IN ($studentIds) AND subject_id IN ($allSubIdsStr)
        ");
        while ($m = $marksRes->fetch_assoc()) {
            $subjectName = $this->subjectsById[$m['subject_id']] ?? 'Unknown';
            $this->results[$m['student_id']]['marks'][$subjectName] = (float) $m['marks'];
            $this->results[$m['student_id']]['subject_full'][$subjectName] = $this->marksInfo[$subjectName]['full_marks'] ?? 0;
            $this->results[$m['student_id']]['subject_pass'][$subjectName] = $this->marksInfo[$subjectName]['pass_marks'] ?? 0;
        }
    }

    private function calculateTotalsAndResults()
    {
        foreach ($this->results as &$st) {
            $totalMarks = 0;
            $totalFull = 0;
            $pass = true;
            $totalGPA = 0;
            $subjectCount = 0;
            $hasNG = false;

            foreach ($st['marks'] as $sub => $mark) {
                $full = $st['subject_full'][$sub] ?? 0;
                $passMark = $st['subject_pass'][$sub] ?? 0;

                $totalMarks += $mark;
                $totalFull += $full;

                $subjectPassed = ($mark >= $passMark);
                if (!$subjectPassed) {
                    $pass = false;
                    $hasNG = true;
                }

                $percent = $full ? ($mark / $full) * 100 : 0;
                [$letter, $gpa] = $this->getGradeAndGPA($percent, $subjectPassed);
                $totalGPA += $gpa;
                $subjectCount++;
            }

            $st['total'] = round($totalMarks, 2);
            $st['percent'] = $totalFull ? round(($totalMarks / $totalFull) * 100, 2) : 0;
            $st['result'] = ($this->view_mode === 'grades') ? '-' : ($pass ? 'Pass' : 'Fail');

            if (($this->view_mode === 'grades' || $this->view_mode === 'consolidated') && $hasNG) {
                $st['letter'] = 'NG';
                $st['gpa'] = 0.0;
            } else {
                [$letter,] = $this->getGradeAndGPA($st['percent'], $pass);
                $st['letter'] = $letter;
                $st['gpa'] = $subjectCount ? round($totalGPA / $subjectCount, 2) : 0;
            }
        }
        unset($st);
    }

    private function sortResults()
    {
        $passedStudents = [];
        $failedStudents = [];

        foreach ($this->results as $student_id => $student) {
            if (strtolower($student['result']) === 'pass') {
                $passedStudents[$student_id] = $student;
            } else {
                $failedStudents[$student_id] = $student;
            }
        }

        if ($this->view_mode === 'grades' || $this->view_mode === 'consolidated') {
            $sortFn = function ($a, $b) {
                $gpaCompare = $b['gpa'] <=> $a['gpa'];
                return $gpaCompare !== 0 ? $gpaCompare : $b['percent'] <=> $a['percent'];
            };
            uasort($passedStudents, $sortFn);
            uasort($failedStudents, $sortFn);
        } else {
            $sortFn = fn($a, $b) => $b['percent'] <=> $a['percent'];
            uasort($passedStudents, $sortFn);
            uasort($failedStudents, $sortFn);
        }

        $this->results = $passedStudents + $failedStudents;
    }

    private function getGradeAndGPA($percent, $isPass = true)
    {
        if (!$isPass || $percent < 35)
            return ['NG', 0.0];
        if ($percent >= 90)
            return ['A+', 4.0];
        if ($percent >= 80)
            return ['A', 3.6];
        if ($percent >= 70)
            return ['B+', 3.2];
        if ($percent >= 60)
            return ['B', 2.8];
        if ($percent >= 50)
            return ['C+', 2.4];
        if ($percent >= 40)
            return ['C', 2.0];
        return ['D', 1.6];
    }

    private function handlePdfExport()
    {
        if (!isset($_GET['exam_id']) || !isset($_GET['class_id'])) {
            die("Required parameters missing for PDF export.");
        }

        $this->view_mode = $_GET['view_mode'] ?? 'marks';
        $this->processResults(
            $_GET['exam_id'],
            intval($_GET['class_id']),
            $_GET['section'] ?? 'all'
        );

        if (empty($this->results) || empty($this->subjects)) {
            die("No results found for the selected exam/class/section.");
        }

        $html = $this->generatePdfHtml();
        $this->generatePdf($html);
    }

    private function generatePdfHtml()
    {
        ob_start();
        ?>
        <style>
            body {
                font-family: Arial, sans-serif;
                margin: 20px;
            }

            h2 {
                text-align: center;
                color: #007BFF;
                margin-bottom: 20px;
            }

            table {
                width: 100%;
                border-collapse: collapse;
                margin-top: 10px;
                font-size: 10px;
            }

            th {
                background-color: #007BFF;
                color: white;
                padding: 6px;
                text-align: center;
            }

            td {
                padding: 5px;
                border: 1px solid #ddd;
                text-align: center;
            }

            .fail-mark {
                background-color: #ffdddd;
            }

            .pass {
                color: #007B00;
                font-weight: bold;
            }

            .fail {
                color: #b00000;
                font-weight: bold;
            }

            .header-info {
                margin-bottom: 15px;
                text-align: center;
                font-size: 12px;
            }
        </style>

        <h2>Student Results - <?= htmlspecialchars($this->view_mode) ?> View</h2>
        <div class="header-info">
            <div><strong>Class:</strong> Grade
                <?= htmlspecialchars($this->results[array_key_first($this->results)]['grade'] ?? '') ?>
                <?= (($_GET['section'] ?? 'all') !== 'all') ? 'Section ' . htmlspecialchars($_GET['section']) : 'All Sections' ?>
            </div>
            <div><strong>Exam:</strong>
                <?= htmlspecialchars($_GET['exam_id'] === '0' ? 'Final Exam' :
                    $this->conn->query("SELECT exam_name FROM exams WHERE id = " . intval($_GET['exam_id']))->fetch_assoc()['exam_name']) ?>
            </div>
        </div>

        <table border="1" cellspacing="0" cellpadding="4">
            <thead>
                <tr>
                    <th style="width: 30px;">No.</th>
                    <th>Name</th>
                    <th>Section</th>
                    <?php foreach ($this->subjects as $subject): ?>
                        <th><?= htmlspecialchars($subject) ?></th>
                    <?php endforeach; ?>

                    <?php if ($this->view_mode !== 'grades'): ?>
                        <th>Total</th>
                        <th>%</th>
                    <?php endif; ?>

                    <?php if ($this->view_mode !== 'marks'): ?>
                        <th>Grade</th>
                        <th>GPA</th>
                    <?php endif; ?>

                    <?php if ($this->view_mode === 'marks'): ?>
                        <th>Result</th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php $i = 1;
                foreach ($this->results as $student_id => $st): ?>
                    <?php $resultClass = strtolower($st['result']) === 'pass' ? 'pass' : 'fail'; ?>
                    <tr>
                        <td><?= $i++ ?></td>
                        <td style="text-align: left;"><?= htmlspecialchars($st['full_name']) ?></td>
                        <td><?= htmlspecialchars($st['section']) ?></td>

                        <?php foreach ($this->subjects as $subject): ?>
                            <?php
                            $mark = $st['marks'][$subject] ?? 0;
                            $full = $st['subject_full'][$subject] ?? 0;
                            $passMark = $st['subject_pass'][$subject] ?? 0;
                            $fail_mark_class = ($mark < $passMark) ? "fail-mark" : "";
                            ?>
                            <td class="<?= $fail_mark_class ?>">
                                <?php
                                if ($this->view_mode === 'grades') {
                                    $percent = $full ? ($mark / $full) * 100 : 0;
                                    [$letter,] = $this->getGradeAndGPA($percent, ($mark >= $passMark));
                                    echo $letter;
                                } elseif ($this->view_mode === 'consolidated') {
                                    $percent = $full ? ($mark / $full) * 100 : 0;
                                    [$letter,] = $this->getGradeAndGPA($percent, ($mark >= $passMark));
                                    echo sprintf("%.2f (%s)", $mark, $letter);
                                } else {
                                    echo sprintf("%.2f", $mark);
                                }
                                ?>
                            </td>
                        <?php endforeach; ?>

                        <?php if ($this->view_mode !== 'grades'): ?>
                            <td><?= $st['total'] ?></td>
                            <td><?= $st['percent'] ?>%</td>
                        <?php endif; ?>

                        <?php if ($this->view_mode !== 'marks'): ?>
                            <td><?= $st['letter'] ?></td>
                            <td><?= $st['gpa'] ?></td>
                        <?php endif; ?>

                        <?php if ($this->view_mode === 'marks'): ?>
                            <td class="<?= $resultClass ?>"><?= $st['result'] ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
        return ob_get_clean();
    }

    private function generatePdf($html)
    {
        $options = new Options();
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', true);
        $options->set('defaultFont', 'Arial');
        $options->set('isPhpEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        if (ob_get_length())
            ob_end_clean();

        $dompdf->stream("results_" . date('Ymd_His') . ".pdf", [
            'Attachment' => false
        ]);
        exit;
    }

    public function renderResultsTable()
    {
        if (!empty($this->results) && !empty($this->subjects)) {
            echo "<table border='1' cellspacing='0' cellpadding='6' style='border-collapse: collapse; width: 100%;'>";
            echo "<thead style='background: #007BFF; color: white;'>";
            echo "<tr>";
            echo "<th style='text-align:center;'>No.</th><th>Name</th><th>Section</th>";
            foreach ($this->subjects as $subject) {
                echo "<th>" . htmlspecialchars($subject) . "</th>";
            }

            if ($this->view_mode !== 'grades') {
                echo "<th>Total</th><th>Percent</th>";
            }
            if ($this->view_mode !== 'marks') {
                echo "<th>Grade</th><th>GPA</th>";
            }
            if ($this->view_mode === 'marks') {
                echo "<th>Result</th>";
            }

            echo "</tr></thead><tbody>";

            $i = 1;
            foreach ($this->results as $student_id => $st) {
                $resultClass = strtolower($st['result']) === 'pass' ? 'pass' : 'fail';
                echo "<tr style='background: " . ($i % 2 === 0 ? '#f9f9f9' : 'white') . "'>";
                echo "<td style='text-align:center;'>" . $i++ . "</td>";
                echo "<td>" . htmlspecialchars($st['full_name']) . "</td>";
                echo "<td>" . htmlspecialchars($st['section']) . "</td>";

                foreach ($this->subjects as $subject) {
                    $mark = $st['marks'][$subject] ?? 0;
                    $full = $st['subject_full'][$subject] ?? 0;
                    $passMark = $st['subject_pass'][$subject] ?? 0;
                    $fail_mark_class = ($mark < $passMark) ? "fail-mark" : "";
                    echo "<td class='{$fail_mark_class}' style='text-align:center;'>";

                    if ($this->view_mode === 'grades') {
                        $percent = $full ? ($mark / $full) * 100 : 0;
                        $subjectPassed = ($mark >= $passMark);
                        [$letter,] = $this->getGradeAndGPA($percent, $subjectPassed);
                        echo $letter;
                    } elseif ($this->view_mode === 'consolidated') {
                        $percent = $full ? ($mark / $full) * 100 : 0;
                        $subjectPassed = ($mark >= $passMark);
                        [$letter,] = $this->getGradeAndGPA($percent, $subjectPassed);
                        echo sprintf("%.2f (%s)", $mark, $letter);
                    } else {
                        echo sprintf("%.2f", $mark);
                    }
                    echo "</td>";
                }

                if ($this->view_mode !== 'grades') {
                    echo "<td style='text-align:center;'>" . $st['total'] . "</td>";
                    echo "<td style='text-align:center;'>" . $st['percent'] . "%</td>";
                }
                if ($this->view_mode !== 'marks') {
                    echo "<td style='text-align:center;'>" . $st['letter'] . "</td>";
                    echo "<td style='text-align:center;'>" . $st['gpa'] . "</td>";
                }
                if ($this->view_mode === 'marks') {
                    echo "<td class='{$resultClass}' style='text-align:center;font-weight:bold;'>" . $st['result'] . "</td>";
                }

                echo "</tr>";
            }
            echo "</tbody></table>";
        } elseif (isset($_GET['exam_id'])) {
            echo "<p>No results found for the selected exam/class/section.</p>";
        }
    }

    public function getExams()
    {
        return $this->exams;
    }

    public function getGroupedClasses()
    {
        if ($this->is_teacher && $this->teacher_class_id) {
            // For teachers, only show their assigned class
            $teacherClass = [];
            $query = $this->conn->query("
                SELECT id AS class_id, grade, section 
                FROM classes 
                WHERE id = {$this->teacher_class_id} AND school_id = {$this->school_id}
            ");
            if ($row = $query->fetch_assoc()) {
                $grade = $row['grade'];
                $teacherClass[$grade] = [
                    'class_id' => $row['class_id'],
                    'grade' => $grade,
                    'sections' => [$row['section']]
                ];
            }
            return $teacherClass;
        }

        return $this->groupedClasses;
    }

    public function getViewMode()
    {
        return $this->view_mode;
    }

    public function isTeacher()
    {
        return $this->is_teacher;
    }

    public function hasTeacherClass()
    {
        return $this->teacher_class_id !== null;
    }
}

// Initialize and handle request
try {
    $resultsManager = new ResultsManager($conn);
    $resultsManager->handleRequest();
} catch (Exception $e) {
    error_log("Error in results manager: " . $e->getMessage());
    die("An error occurred while processing your request. Please try again later.");
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <title><?= $resultsManager->isTeacher() ? 'My Class Results' : 'Manage Results' ?></title>
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <style>
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: #f0f4f8;
            margin: 0;
            color: #333;
        }

        .container {
            max-width: 1200px;
            margin: auto;
            background: white;
            padding: 20px 30px 40px;
            border-radius: 8px;
            box-shadow: 0 8px 16px rgba(0, 0, 0, 0.1);
        }

        h2 {
            color: #007BFF;
            margin-bottom: 20px;
            font-weight: 700;
            text-align: center;
        }

        form.form-exam {
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 25px;
            justify-content: center;
        }

        form label {
            font-weight: 600;
            margin-bottom: 6px;
            display: block;
            color: #444;
        }

        form select {
            padding: 8px 12px;
            border-radius: 6px;
            border: 1.8px solid #ccc;
            min-width: 160px;
            font-size: 15px;
            cursor: pointer;
            transition: border-color 0.3s ease, box-shadow 0.3s ease;
            background: white;
            appearance: none;
            background-image: url('data:image/svg+xml;utf8,<svg fill="gray" height="12" viewBox="0 0 24 24" width="12" xmlns="http://www.w3.org/2000/svg"><path d="M7 10l5 5 5-5z"/></svg>');
            background-repeat: no-repeat;
            background-position: right 10px center;
            background-size: 12px;
        }

        form select:focus {
            outline: none;
            border-color: #007BFF;
            box-shadow: 0 0 6px #007BFFaa;
            background-color: #fff;
        }

        .result-btn {
            background: #007BFF;
            border: none;
            padding: 10px 18px;
            color: white;
            font-weight: 600;
            border-radius: 6px;
            cursor: pointer;
            transition: background-color 0.25s ease;
            min-width: 140px;
            box-shadow: 0 2px 8px #007BFFaa;
            user-select: none;
        }

        .result-btn:hover {
            background: #0056b3;
            box-shadow: 0 4px 12px #0056b3bb;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 5px;
            font-size: 14px;
        }

        thead tr {
            background-color: #007BFF;
            color: #fff;
            font-weight: 700;
        }

        th,
        td {
            border: 1px solid #ddd;
            padding: 8px 10px;
            text-align: left;
            vertical-align: middle;
        }

        tbody tr:nth-child(even) {
            background-color: #f9f9f9;
        }

        tbody tr:hover {
            background-color: #e6f2ff;
        }

        .fail-mark {
            background-color: #fddede;
            color: #a40000;
            font-weight: 600;
            text-align: center;
        }

        .pass {
            color: #007B00;
        }

        .fail {
            color: #b00000;
        }

        .alert {
            padding: 15px;
            margin-bottom: 20px;
            border: 1px solid transparent;
            border-radius: 4px;
        }

        .alert-warning {
            color: #8a6d3b;
            background-color: #fcf8e3;
            border-color: #faebcc;
        }

        .fixed-class-display {
            padding: 8px 12px;
            background: #f0f0f0;
            border-radius: 6px;
            border: 1px solid #ddd;
            min-height: 36px;
            display: flex;
            align-items: center;
        }

        .error-message {
            color: #dc3545;
            padding: 15px;
            margin: 20px 0;
            border: 1px solid #f5c6cb;
            background-color: #f8d7da;
            border-radius: 4px;
        }

        @media (max-width: 900px) {
            form.form-exam {
                flex-direction: column;
                align-items: center;
            }

            form select,
            .result-btn {
                min-width: 250px;
            }
        }
    </style>
</head>

<body>
    <div class="container">
        <h2><?= $resultsManager->isTeacher() ? 'My Class Results' : 'Student Results' ?></h2>

        <?php if ($resultsManager->isTeacher() && !$resultsManager->hasTeacherClass()): ?>
            <div class="alert alert-warning">
                <?php if ($conn->error): ?>
                    <div class="error-message">
                        Database error: <?= htmlspecialchars($conn->error) ?>
                    </div>
                <?php endif; ?>

                You are not assigned as a class teacher for any class. Please contact administration.
            </div>
        <?php else: ?>
            <form class="form-exam" method="GET">
                <div>
                    <label for="exam_id">Exam:</label>
                    <select name="exam_id" id="exam_id" required>
                        <option value="">-- Select Exam --</option>
                        <?php foreach ($resultsManager->getExams() as $exam): ?>
                            <option value="<?= $exam['id'] ?>" <?= isset($_GET['exam_id']) && $_GET['exam_id'] == $exam['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($exam['exam_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <?php if (!$resultsManager->isTeacher()): ?>
                    <!-- Regular admin view with all classes -->
                    <div>
                        <label for="class_id">Class:</label>
                        <select name="class_id" id="class_id" required>
                            <option value="">-- Select Class --</option>
                            <?php foreach ($resultsManager->getGroupedClasses() as $grade => $class): ?>
                                <option value="<?= $class['class_id'] ?>"
                                    data-sections="<?= htmlspecialchars(implode(',', $class['sections'])) ?>"
                                    <?= isset($_GET['class_id']) && $_GET['class_id'] == $class['class_id'] ? 'selected' : '' ?>>
                                    Grade <?= htmlspecialchars($grade) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label for="section_id">Section:</label>
                        <select name="section" id="section_id">
                            <option value="all">All Sections</option>
                            <?php
                            if (isset($_GET['class_id'])) {
                                $selectedClassId = $_GET['class_id'];
                                $selectedClass = null;
                                foreach ($resultsManager->getGroupedClasses() as $grade => $class) {
                                    if ($class['class_id'] == $selectedClassId) {
                                        $selectedClass = $class;
                                        break;
                                    }
                                }
                                if ($selectedClass) {
                                    $sections = $conn->query("
                                        SELECT DISTINCT section 
                                        FROM classes 
                                        WHERE grade = '" . $conn->real_escape_string($selectedClass['grade']) . "' 
                                        AND school_id = {$_SESSION['school_id']}
                                        ORDER BY section
                                    ");
                                    while ($sec = $sections->fetch_assoc()) {
                                        $selected = ($_GET['section'] ?? '') == $sec['section'] ? 'selected' : '';
                                        echo "<option value='" . htmlspecialchars($sec['section']) . "' $selected>" . htmlspecialchars($sec['section']) . "</option>";
                                    }
                                }
                            }
                            ?>
                        </select>
                    </div>
                <?php else: ?>
                    <!-- Teacher view - only their class -->
                    <?php
                    $teacherClass = $resultsManager->getGroupedClasses();
                    if (!empty($teacherClass)) {
                        $class = current($teacherClass); // Get first (and only) class
                        $class_id = $class['class_id'];
                        $grade = $class['grade'];
                        $section = $class['sections'][0];
                        ?>
                        <input type="hidden" name="class_id" value="<?= $class_id ?>">
                        <input type="hidden" name="section" value="<?= $section ?>">
                        <div>
                            <label>Class:</label>
                            <div class="fixed-class-display">
                                Grade <?= htmlspecialchars($grade) ?> - Section <?= htmlspecialchars($section) ?>
                            </div>
                        </div>
                    <?php } ?>
                <?php endif; ?>

                <div>
                    <label for="view_mode">View Mode:</label>
                    <select name="view_mode" id="view_mode" required>
                        <option value="marks" <?= $resultsManager->getViewMode() === 'marks' ? 'selected' : '' ?>>Marks
                        </option>
                        <option value="grades" <?= $resultsManager->getViewMode() === 'grades' ? 'selected' : '' ?>>Grades
                        </option>
                        <option value="consolidated" <?= $resultsManager->getViewMode() === 'consolidated' ? 'selected' : '' ?>>Consolidated</option>
                    </select>
                </div>

                <div style="align-self: flex-end; display:flex; gap: 10px;">
                    <button class="result-btn" type="submit">Show Results</button>
                    <?php if (isset($_GET['exam_id']) && isset($_GET['class_id'])): ?>
                        <a href="?<?=
                            http_build_query([
                                'export' => 'pdf',
                                'exam_id' => $_GET['exam_id'],
                                'class_id' => $_GET['class_id'],
                                'section' => $_GET['section'] ?? 'all',
                                'view_mode' => $_GET['view_mode'] ?? 'marks'
                            ])
                            ?>" target="_blank" class="result-btn" style="background-color: #dc3545;">Export PDF</a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if (!$resultsManager->isTeacher()): ?>
                <script>
                    $(function () {
                        function populateSections() {
                            const sel = $('#class_id option:selected');
                            const sections = sel.data('sections') || '';
                            const chosen = '<?= $_GET['section'] ?? '' ?>';
                            let opts = '<option value="all">All Sections</option>';
                            if (sections) {
                                sections.split(',').forEach(sec => {
                                    sec = sec.trim();
                                    opts += `<option value="${sec}" ${chosen === sec ? 'selected' : ''}>${sec}</option>`;
                                });
                            }
                            $('#section_id').html(opts);
                        }
                        $('#class_id').on('change', populateSections);
                        populateSections();
                    });
                </script>
            <?php endif; ?>

            <div class="table-wrapper">
                <?php $resultsManager->renderResultsTable(); ?>
            </div>
        <?php endif; ?>
    </div>
</body>

</html>