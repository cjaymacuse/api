<?php
include "connection.php";
include "headers.php";

class Transaction
{
    function getStudentsDetailsAndStudentDutyAssign($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        $sql = "
        SELECT 
            p.stud_active_id, 
            a.stud_name AS StudentFullname, 
            e.sub_code, 
            e.sub_descriptive_title, 
            e.sub_section, 
            e.sub_time, 
            e.sub_room, 
            f.day_name AS F2F_Day, 
            n.day_name AS RC_Day, 
            m.day_name AS F2F_Day_Office, 
            g.supM_name AS AdvisorFullname, 
            i.dutyH_name AS TotalDutyHours, 
            dept_name, 
            d.offT_time, 
            j.build_name, 
            h.learning_name,
            (i.dutyH_name - IFNULL((
                SELECT SUM(TIMESTAMPDIFF(HOUR, k2.dtr_current_time_in, k2.dtr_current_time_out))
                FROM tbl_dtr AS k2
                WHERE k2.dtr_assign_stud_id = b.assign_stud_id
            ), 0)) AS RemainingHours,
            (
                SELECT IFNULL(SUM(TIMESTAMPDIFF(HOUR, k3.dtr_current_time_in, k3.dtr_current_time_out)), 0)
                FROM tbl_dtr AS k3
                WHERE k3.dtr_assign_stud_id = b.assign_stud_id
            ) AS TotalRenderedHours,

            b.assign_render_status 

        FROM tbl_scholars AS a
        INNER JOIN tbl_activescholars AS p ON p.stud_active_id = a.stud_id
        LEFT JOIN tbl_assign_scholars AS b ON b.assign_stud_id = p.stud_active_id
        LEFT JOIN tbl_office_master AS c ON c.off_id = b.assign_office_id
        LEFT JOIN tbl_office_type AS d ON d.offT_id = c.off_type_id
        LEFT JOIN tbl_subjects AS e ON e.sub_id = c.off_subject_id
        LEFT JOIN tbl_day AS f ON f.day_id = e.sub_day_f2f_id 
        		LEFT JOIN tbl_supervisors_master AS g 
  		ON g.supM_id = e.sub_supM_id OR g.supM_id = d.offT_supM_id
        LEFT JOIN tbl_learning_modalities AS h ON h.learning_id = e.sub_learning_modalities_id
        LEFT JOIN tbl_duty_hours AS i ON i.dutyH_id = b.assign_duty_hours_id
        LEFT JOIN tbl_department AS o ON o.dept_id = d.offT_dept_id
        LEFT JOIN tbl_building AS j ON j.build_id = o.dept_build_id
        LEFT JOIN tbl_dtr AS k ON k.dtr_assign_stud_id = b.assign_id
        LEFT JOIN tbl_day AS m ON m.day_id = d.offT_day_id
        LEFT JOIN tbl_day AS n ON n.day_id = e.sub_day_rc_id 

        WHERE stud_active_id = :stud_active_id
        ORDER BY k.dtr_current_time_in DESC 
        LIMIT 1
        ";

        $stmt = $conn->prepare($sql);
        $stmt->bindParam(':stud_active_id', $json['stud_active_id']);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return json_encode($result);
    }


    function getStudentDtr($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        $stud_active_id = $json['stud_active_id'];

        // Fetch DTR records
        $sqlDtr = "
        SELECT 
            a.stud_active_id, 
            b.stud_name AS StudentFullname, 
            d.dtr_date AS record_date, 
            e.session_name, 
            TIME(d.dtr_current_time_in) AS dtr_time_in, 
            TIME(d.dtr_current_time_out) AS dtr_time_out,
            TIMEDIFF(TIME(d.dtr_current_time_out), TIME(d.dtr_current_time_in)) AS TotalRendered,
            NULL AS adjustment_reason,
            NULL AS adjustment_deducted,
            'DTR' AS source
        FROM 
            tbl_activescholars AS a
        INNER JOIN tbl_scholars AS b ON b.stud_id = a.stud_active_id
        LEFT JOIN tbl_assign_scholars AS c ON c.assign_stud_id = a.stud_active_id
        LEFT JOIN tbl_dtr AS d ON d.dtr_assign_stud_id = c.assign_stud_id
        LEFT JOIN tbl_academic_session AS e ON e.session_id = c.assign_session_id
        WHERE a.stud_active_id = :stud_active_id
    ";

        $stmtDtr = $conn->prepare($sqlDtr);
        $stmtDtr->bindParam(':stud_active_id', $stud_active_id);
        $stmtDtr->execute();
        $dtrRecords = $stmtDtr->fetchAll(PDO::FETCH_ASSOC);

        // Fetch Adjustment records
        $sqlAdj = "
        SELECT 
            a.stud_active_id,
            b.stud_name AS StudentFullname,
            DATE(adj.adj_timestamp) AS record_date,
            e.session_name,
            NULL AS dtr_time_in,
            NULL AS dtr_time_out,
            NULL AS TotalRendered,
            adj.adj_reason AS adjustment_reason,
            adj.adj_hours AS adjustment_deducted,
            'ADJUSTMENT' AS source
        FROM 
            tbl_activescholars AS a
        INNER JOIN tbl_scholars AS b ON b.stud_id = a.stud_active_id
        LEFT JOIN tbl_assign_scholars AS c ON c.assign_stud_id = a.stud_active_id
        LEFT JOIN tbl_adjustment AS adj ON adj.adj_student_id = a.stud_active_id
        LEFT JOIN tbl_academic_session AS e ON e.session_id = adj.adj_session_id
        WHERE a.stud_active_id = :stud_active_id
    ";

        $stmtAdj = $conn->prepare($sqlAdj);
        $stmtAdj->bindParam(':stud_active_id', $stud_active_id);
        $stmtAdj->execute();
        $adjRecords = $stmtAdj->fetchAll(PDO::FETCH_ASSOC);

        // Merge DTR and Adjustment records
        $result = array_merge($dtrRecords, $adjRecords);

        // Sort by date
        usort($result, function ($a, $b) {
            return strtotime($a['record_date']) <=> strtotime($b['record_date']);
        });

        // Calculate total rendered seconds from DTR only
        $totalRendered = 0;
        foreach ($result as $row) {
            if ($row['source'] === 'DTR' && !empty($row['TotalRendered']) && preg_match('/^\d{2}:\d{2}:\d{2}$/', $row['TotalRendered'])) {
                list($hours, $minutes, $seconds) = explode(":", $row['TotalRendered']);
                $totalRendered += ($hours * 3600) + ($minutes * 60) + $seconds;
            }
        }

        $totalHours = floor($totalRendered / 3600);
        $totalMinutes = floor(($totalRendered % 3600) / 60);
        $totalSeconds = $totalRendered % 60;
        $totalRenderedFormatted = sprintf("%02d:%02d:%02d", $totalHours, $totalMinutes, $totalSeconds);

        foreach ($result as $key => $row) {
            $result[$key]['TotalRenderedForStudent'] = $totalRenderedFormatted;
        }

        return json_encode($result);
    }



    function studentsAttendance($json)
    {
        include "connection.php";
        date_default_timezone_set('Asia/Manila');

        $json = json_decode($json, true);
        $scannedID = $json['stud_active_id'];
        $advisorId = $json['advisor_id'];
        $currentDate = date('Y-m-d');
        $currentTime = date('H:i:s');
        $todayDayId = date('N'); // 1 = Monday, ..., 7 = Sunday

        // Get current active academic session
        $sessionSql = "SELECT session_id FROM tbl_academic_session WHERE session_status = 1 LIMIT 1";
        $sessionStmt = $conn->prepare($sessionSql);
        $sessionStmt->execute();
        $sessionResult = $sessionStmt->fetch(PDO::FETCH_ASSOC);

        if (!$sessionResult) {
            return json_encode(["error" => "No active academic session found."]);
        }

        $dtr_academic_session_id = $sessionResult['session_id'];

        // Check student assignment
        $sqlCheckAssignment = "
        SELECT assign_stud_id 
        FROM tbl_assign_scholars 
        WHERE assign_stud_id = :scannedID
    ";
        $stmtCheckAssignment = $conn->prepare($sqlCheckAssignment);
        $stmtCheckAssignment->bindValue(':scannedID', $scannedID);
        $stmtCheckAssignment->execute();
        $assignment = $stmtCheckAssignment->fetch(PDO::FETCH_ASSOC);

        if (empty($assignment['assign_stud_id'])) {
            return json_encode(["error" => "Error: No valid assignment found for this student."]);
        }

        // Validate student-supervisor relationship
        $sqlValidateRelation = "
SELECT a.assign_stud_id
    FROM tbl_assign_scholars AS a
    LEFT JOIN tbl_office_master AS b ON b.off_id = a.assign_office_id
    LEFT JOIN tbl_subjects AS c ON c.sub_id = b.off_subject_id
    LEFT JOIN tbl_office_type AS ot ON ot.offT_id = b.off_type_id
    LEFT JOIN tbl_supervisors_master AS sm_subj ON sm_subj.supM_id = c.sub_supM_id
    LEFT JOIN tbl_supervisors_master AS sm_type ON sm_type.supM_id = ot.offT_supM_id
    WHERE a.assign_stud_id = :scannedID
      AND (:advisor_id1 = sm_subj.supM_email OR :advisor_id2 = sm_type.supM_email)
    LIMIT 1
    ";
        $stmtValidateRelation = $conn->prepare($sqlValidateRelation);
        $stmtValidateRelation->bindValue(':advisor_id1', $advisorId);
        $stmtValidateRelation->bindValue(':advisor_id2', $advisorId);
        $stmtValidateRelation->bindValue(':scannedID', $scannedID);
        $stmtValidateRelation->execute();
        $validRelation = $stmtValidateRelation->fetch(PDO::FETCH_ASSOC);

        if (empty($validRelation['assign_stud_id'])) {
            return json_encode(["error" => "Error: Student is not assigned to this supervisor."]);
        }

        // Get schedule day, time range, and assignment mode
        $sqlDayCheck = "
        SELECT 
            s.sub_day_f2f_id,
            t.offT_day_id,
            s.sub_time AS sub_time_range,
            t.offT_time AS offT_time_range,
            a.assign_mode_id,
            a.assign_stud_id
        FROM tbl_assign_scholars AS a
        LEFT JOIN tbl_office_master AS b ON b.off_id = a.assign_office_id
        LEFT JOIN tbl_subjects AS s ON s.sub_id = b.off_subject_id
        LEFT JOIN tbl_office_type AS t ON t.offT_id = b.off_type_id
        WHERE a.assign_stud_id = :scannedID
        LIMIT 1
    ";
        $stmtDayCheck = $conn->prepare($sqlDayCheck);
        $stmtDayCheck->bindValue(':scannedID', $scannedID);
        $stmtDayCheck->execute();
        $dayData = $stmtDayCheck->fetch(PDO::FETCH_ASSOC);

        if (!$dayData) {
            return json_encode(["error" => "Unable to fetch subject or office schedule."]);
        }

        // SF (Student Facilitator) specific validation
        $isSF = ($dayData['assign_mode_id'] == 1);
        
        if ($isSF) {
            // Get the assigned duty time for SF
            $dutyTime = null;
            if (!empty($dayData['sub_time_range']) && strpos($dayData['sub_time_range'], '-') !== false) {
                $dutyTime = $dayData['sub_time_range'];
            } elseif (!empty($dayData['offT_time_range']) && strpos($dayData['offT_time_range'], '-') !== false) {
                $dutyTime = $dayData['offT_time_range'];
            }
            
            if ($dutyTime) {
                list($startTimeRaw, $endTimeRaw) = explode('-', $dutyTime);
                $startTime = date("H:i:s", strtotime(trim($startTimeRaw)));
                $endTime = date("H:i:s", strtotime(trim($endTimeRaw)));
                
                // Calculate 15 minutes after start time and 15 minutes after end time
                $startTimePlus15 = date("H:i:s", strtotime($startTime . ' +15 minutes'));
                $endTimePlus15 = date("H:i:s", strtotime($endTime . ' +15 minutes'));
                
                // Check if current time is within the valid scanning window
                if ($currentTime < $startTime) {
                    return json_encode([
                        "error" => "You cannot scan attendance yet. Your duty starts at $startTime.",
                        "type" => "sf_duty_too_early",
                        "duty_start_time" => $startTime,
                        "duty_end_time" => $endTime
                    ]);
                }
                
                if ($currentTime > $endTimePlus15) {
                    return json_encode([
                        "error" => "You cannot scan attendance anymore. Your duty ended at $endTime and the 15-minute grace period has expired.",
                        "type" => "sf_duty_expired",
                        "duty_start_time" => $startTime,
                        "duty_end_time" => $endTime
                    ]);
                }
            }
        }

        // if ($dayData['sub_day_f2f_id'] != $todayDayId && $dayData['offT_day_id'] != $todayDayId) {
        //     return json_encode(["error" => "You cannot scan attendance today. It’s not your assigned schedule."]);
        // }

        // Determine time range (subject > office type fallback)
        // $startTime = null;
        // $endTime = null;

        // if (!empty($dayData['sub_time_range']) && strpos($dayData['sub_time_range'], '-') !== false) {
        //     list($startTimeRaw, $endTimeRaw) = explode('-', $dayData['sub_time_range']);
        //     $startTime = date("H:i:s", strtotime(trim($startTimeRaw)));
        //     $endTime = date("H:i:s", strtotime(trim($endTimeRaw)));
        // } elseif (!empty($dayData['offT_time_range']) && strpos($dayData['offT_time_range'], '-') !== false) {
        //     list($startTimeRaw, $endTimeRaw) = explode('-', $dayData['offT_time_range']);
        //     $startTime = date("H:i:s", strtotime(trim($startTimeRaw)));
        //     $endTime = date("H:i:s", strtotime(trim($endTimeRaw)));
        // } else {
        //     return json_encode(["error" => "Invalid or missing time range format."]);
        // }

        // if ($currentTime < $startTime || $currentTime > $endTime) {
        //     return json_encode(["error" => "You can only scan between $startTime and $endTime."]);
        // }

        // Check existing DTR record
        $sqlCheckDtr = "
        SELECT dtr_id, dtr_current_time_in, dtr_current_time_out 
        FROM tbl_dtr 
        WHERE dtr_assign_stud_id = :scannedID AND dtr_date = :currentDate
        ORDER BY dtr_id DESC
        LIMIT 1
    ";
        $stmtCheckDtr = $conn->prepare($sqlCheckDtr);
        $stmtCheckDtr->bindValue(':scannedID', $scannedID);
        $stmtCheckDtr->bindValue(':currentDate', $currentDate);
        $stmtCheckDtr->execute();
        $dtrRecord = $stmtCheckDtr->fetch(PDO::FETCH_ASSOC);

        // SF-specific time validation for time-in and time-out
        if ($isSF && $dutyTime) {
            list($startTimeRaw, $endTimeRaw) = explode('-', $dutyTime);
            $startTime = date("H:i:s", strtotime(trim($startTimeRaw)));
            $endTime = date("H:i:s", strtotime(trim($endTimeRaw)));
            $startTimePlus15 = date("H:i:s", strtotime($startTime . ' +15 minutes'));
            $endTimePlus15 = date("H:i:s", strtotime($endTime . ' +15 minutes'));
            
            // Insert time in (no record today)
            if (empty($dtrRecord)) {
                // Check if trying to time-in too early
                if ($currentTime < $startTime) {
                    return json_encode([
                        "error" => "You cannot scan attendance yet. Your duty starts at $startTime.",
                        "type" => "sf_duty_too_early",
                        "duty_start_time" => $startTime,
                        "duty_end_time" => $endTime
                    ]);
                }
                
                // Check if trying to time-in too late (after 15 minutes)
                if ($currentTime > $startTimePlus15) {
                    return json_encode([
                        "error" => "You are late! You cannot scan attendance anymore. Your duty started at $startTime and the 15-minute grace period has expired at $startTimePlus15.",
                        "type" => "sf_duty_late_timein",
                        "duty_start_time" => $startTime,
                        "duty_end_time" => $endTime
                    ]);
                }
                
                $sqlInsertTimeIn = "
                INSERT INTO tbl_dtr (dtr_assign_stud_id, dtr_date, dtr_current_time_in, dtr_academic_session_id) 
                VALUES (:scannedID, :currentDate, :currentTime, :session_id)
            ";
                $stmtInsertTimeIn = $conn->prepare($sqlInsertTimeIn);
                $stmtInsertTimeIn->bindValue(':scannedID', $scannedID);
                $stmtInsertTimeIn->bindValue(':currentDate', $currentDate);
                $stmtInsertTimeIn->bindValue(':currentTime', $currentTime);
                $stmtInsertTimeIn->bindValue(':session_id', $dtr_academic_session_id);
                return $stmtInsertTimeIn->execute() ? json_encode([1]) : json_encode([0]);
            }

            // Update time out (if time_in exists but time_out is empty)
            if (!empty($dtrRecord['dtr_current_time_in']) && empty($dtrRecord['dtr_current_time_out'])) {
                // Check if trying to time-out too early (before duty end time)
                if ($currentTime < $endTime) {
                    return json_encode([
                        "error" => "You cannot scan time-out yet. Your duty ends at $endTime.",
                        "type" => "sf_duty_too_early_timeout",
                        "duty_start_time" => $startTime,
                        "duty_end_time" => $endTime
                    ]);
                }
                
                // Check if trying to time-out too late (after 15 minutes grace period)
                if ($currentTime > $endTimePlus15) {
                    return json_encode([
                        "error" => "You cannot scan time-out anymore. Your duty ended at $endTime and the 15-minute grace period has expired.",
                        "type" => "sf_duty_late_timeout",
                        "duty_start_time" => $startTime,
                        "duty_end_time" => $endTime
                    ]);
                }
                
                $sqlUpdateTimeOut = "
                UPDATE tbl_dtr 
                SET dtr_current_time_out = :currentTime
                WHERE dtr_id = :dtr_id
            ";
                $stmtUpdateTimeOut = $conn->prepare($sqlUpdateTimeOut);
                $stmtUpdateTimeOut->bindValue(':currentTime', $currentTime);
                $stmtUpdateTimeOut->bindValue(':dtr_id', $dtrRecord['dtr_id']);
                return $stmtUpdateTimeOut->execute() ? json_encode([1]) : json_encode([0]);
            }

            // For SF, prevent multiple sessions in one day
            if (!empty($dtrRecord['dtr_current_time_in']) && !empty($dtrRecord['dtr_current_time_out'])) {
                return json_encode(["error" => "You have already completed your duty for today. SF duties are limited to one session per day."]);
            }
        } else {
            // Original logic for non-SF duties
        // Insert time in (no record today)
        if (empty($dtrRecord)) {
            $sqlInsertTimeIn = "
            INSERT INTO tbl_dtr (dtr_assign_stud_id, dtr_date, dtr_current_time_in, dtr_academic_session_id) 
            VALUES (:scannedID, :currentDate, :currentTime, :session_id)
        ";
            $stmtInsertTimeIn = $conn->prepare($sqlInsertTimeIn);
            $stmtInsertTimeIn->bindValue(':scannedID', $scannedID);
            $stmtInsertTimeIn->bindValue(':currentDate', $currentDate);
            $stmtInsertTimeIn->bindValue(':currentTime', $currentTime);
            $stmtInsertTimeIn->bindValue(':session_id', $dtr_academic_session_id);
            return $stmtInsertTimeIn->execute() ? json_encode([1]) : json_encode([0]);
        }

        // Update time out (if time_in exists but time_out is empty)
        if (!empty($dtrRecord['dtr_current_time_in']) && empty($dtrRecord['dtr_current_time_out'])) {
            $sqlUpdateTimeOut = "
            UPDATE tbl_dtr 
            SET dtr_current_time_out = :currentTime
            WHERE dtr_id = :dtr_id
        ";
            $stmtUpdateTimeOut = $conn->prepare($sqlUpdateTimeOut);
            $stmtUpdateTimeOut->bindValue(':currentTime', $currentTime);
            $stmtUpdateTimeOut->bindValue(':dtr_id', $dtrRecord['dtr_id']);
            return $stmtUpdateTimeOut->execute() ? json_encode([1]) : json_encode([0]);
        }

        // Insert new DTR session if both time_in and time_out already exist
        if (!empty($dtrRecord['dtr_current_time_in']) && !empty($dtrRecord['dtr_current_time_out'])) {
            $sqlInsertNextSession = "
            INSERT INTO tbl_dtr (dtr_assign_stud_id, dtr_date, dtr_current_time_in, dtr_academic_session_id) 
            VALUES (:scannedID, :currentDate, :currentTime, :session_id)
        ";
            $stmtInsertNextSession = $conn->prepare($sqlInsertNextSession);
            $stmtInsertNextSession->bindValue(':scannedID', $scannedID);
            $stmtInsertNextSession->bindValue(':currentDate', $currentDate);
            $stmtInsertNextSession->bindValue(':currentTime', $currentTime);
            $stmtInsertNextSession->bindValue(':session_id', $dtr_academic_session_id);
            return $stmtInsertNextSession->execute() ? json_encode([1]) : json_encode([0]);
            }
        }

        return json_encode([0]);
    }

    function getSFDutyInfo($json)
    {
        include "connection.php";
        date_default_timezone_set('Asia/Manila');

        $json = json_decode($json, true);
        $scannedID = $json['stud_active_id'];
        $currentDate = date('Y-m-d');
        $currentTime = date('H:i:s');

        // Get SF duty information
        $sqlSFDuty = "
        SELECT 
            s.sub_time AS sub_time_range,
            t.offT_time AS offT_time_range,
            a.assign_mode_id,
            dtr_current_time_in,
            dtr_current_time_out
        FROM tbl_assign_scholars AS a
        LEFT JOIN tbl_office_master AS b ON b.off_id = a.assign_office_id
        LEFT JOIN tbl_subjects AS s ON s.sub_id = b.off_subject_id
        LEFT JOIN tbl_office_type AS t ON t.offT_id = b.off_type_id
        LEFT JOIN tbl_dtr AS d ON d.dtr_assign_stud_id = a.assign_stud_id AND d.dtr_date = :currentDate
        WHERE a.assign_stud_id = :scannedID AND a.assign_mode_id = 1
        ORDER BY d.dtr_id DESC
        LIMIT 1
    ";
        
        $stmtSFDuty = $conn->prepare($sqlSFDuty);
        $stmtSFDuty->bindValue(':scannedID', $scannedID);
        $stmtSFDuty->bindValue(':currentDate', $currentDate);
        $stmtSFDuty->execute();
        $sfDutyData = $stmtSFDuty->fetch(PDO::FETCH_ASSOC);

        if (!$sfDutyData) {
            return json_encode(["error" => "No SF duty found for this student."]);
        }

        $dutyTime = null;
        if (!empty($sfDutyData['sub_time_range']) && strpos($sfDutyData['sub_time_range'], '-') !== false) {
            $dutyTime = $sfDutyData['sub_time_range'];
        } elseif (!empty($sfDutyData['offT_time_range']) && strpos($sfDutyData['offT_time_range'], '-') !== false) {
            $dutyTime = $sfDutyData['offT_time_range'];
        }

        if ($dutyTime) {
            list($startTimeRaw, $endTimeRaw) = explode('-', $dutyTime);
            $startTime = date("H:i:s", strtotime(trim($startTimeRaw)));
            $endTime = date("H:i:s", strtotime(trim($endTimeRaw)));
            $startTimePlus15 = date("H:i:s", strtotime($startTime . ' +15 minutes'));
            $endTimePlus15 = date("H:i:s", strtotime($endTime . ' +15 minutes'));
            
            $canTimeIn = false;
            $canTimeOut = false;
            $timeInStatus = "not_started";
            $timeOutStatus = "not_available";
            
            // Check time-in status
            if (empty($sfDutyData['dtr_current_time_in'])) {
                if ($currentTime >= $startTime && $currentTime <= $startTimePlus15) {
                    $canTimeIn = true;
                    $timeInStatus = "available";
                } elseif ($currentTime < $startTime) {
                    $timeInStatus = "too_early";
                } else {
                    $timeInStatus = "too_late";
                }
            } else {
                $timeInStatus = "completed";
            }
            
            // Check time-out status
            if (!empty($sfDutyData['dtr_current_time_in']) && empty($sfDutyData['dtr_current_time_out'])) {
                if ($currentTime >= $endTime && $currentTime <= $endTimePlus15) {
                    $canTimeOut = true;
                    $timeOutStatus = "available";
                } elseif ($currentTime < $endTime) {
                    $timeOutStatus = "too_early";
                } else {
                    $timeOutStatus = "too_late";
                }
            } elseif (!empty($sfDutyData['dtr_current_time_out'])) {
                $timeOutStatus = "completed";
            }

            return json_encode([
                "duty_start_time" => $startTime,
                "duty_end_time" => $endTime,
                "time_in_deadline" => $startTimePlus15,
                "time_out_deadline" => $endTimePlus15,
                "current_time" => $currentTime,
                "time_in_status" => $timeInStatus,
                "time_out_status" => $timeOutStatus,
                "can_time_in" => $canTimeIn,
                "can_time_out" => $canTimeOut,
                "time_in_completed" => !empty($sfDutyData['dtr_current_time_in']),
                "time_out_completed" => !empty($sfDutyData['dtr_current_time_out']),
                "duty_completed" => !empty($sfDutyData['dtr_current_time_in']) && !empty($sfDutyData['dtr_current_time_out'])
            ]);
        }

        return json_encode(["error" => "Invalid duty time format."]);
    }







    function getAssignedScholars($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        $supM_email = $json['supM_email'];

        $filteredResult = [];

        // Query for sub_supM_id
        $sqlSubSup = "SELECT b.stud_active_id, a.stud_name AS Fullname, a.stud_contactNumber, a.stud_email,
                              sub_code, sub_descriptive_title, g.sub_section, sub_time, sub_room,
                              f.dutyH_name, c.assign_render_status, c.assign_evaluation_status, i.assignment_name
                       FROM tbl_scholars AS a
                       INNER JOIN tbl_activescholars AS b ON b.stud_active_id = a.stud_id
                       LEFT JOIN tbl_assign_scholars AS c ON c.assign_stud_id = b.stud_active_id
                       LEFT JOIN tbl_office_master AS d ON d.off_id = c.assign_office_id
                       LEFT JOIN tbl_office_type AS e ON e.offT_id = d.off_type_id
                       LEFT JOIN tbl_duty_hours AS f ON f.dutyH_id = c.assign_duty_hours_id
                       LEFT JOIN tbl_subjects AS g ON g.sub_id = d.off_subject_id
                       LEFT JOIN tbl_supervisors_master AS h ON h.supM_id = g.sub_supM_id
                       LEFT JOIN tbl_assignment_mode AS i ON i.assignment_id = c.assign_mode_id
                       WHERE h.supM_email = :supM_email AND c.assign_evaluation_status = 0
                       GROUP BY b.stud_active_id";

        $stmtSubSup = $conn->prepare($sqlSubSup);
        $stmtSubSup->bindParam(":supM_email", $supM_email);
        $stmtSubSup->execute();
        $resultSubSup = $stmtSubSup->fetchAll(PDO::FETCH_ASSOC);

        foreach ($resultSubSup as $row) {
            $filteredResult[] = [
                'stud_active_id' => $row['stud_active_id'],
                'Fullname' => $row['Fullname'],
                'stud_contactNumber' => $row['stud_contactNumber'],
                'stud_email' => $row['stud_email'],
                'sub_code' => $row['sub_code'],
                'sub_descriptive_title' => $row['sub_descriptive_title'],
                'sub_section' => $row['sub_section'] ?? null,
                'sub_time' => $row['sub_time'],
                'sub_room' => $row['sub_room'],
                'assign_render_status' => $row['assign_render_status'],
                'assign_evaluation_status' => $row['assign_evaluation_status'],
                'dutyH_name' => $row['dutyH_name'],
                'assignment_name' => $row['assignment_name']
            ];
        }

        // Query for offT_supM_id
        $sqlOffTSup = "SELECT b.stud_active_id, a.stud_name AS Fullname, a.stud_contactNumber, a.stud_email,
                              h.dutyH_name, f.build_name, g.day_name, c.assign_render_status,
                              dept_name, c.assign_evaluation_status, i.assignment_name
                       FROM tbl_scholars AS a
                       INNER JOIN tbl_activescholars AS b ON b.stud_active_id = a.stud_id
                       LEFT JOIN tbl_assign_scholars AS c ON c.assign_stud_id = b.stud_active_id
                       LEFT JOIN tbl_office_master AS d ON d.off_id = c.assign_office_id
                       LEFT JOIN tbl_office_type AS e ON e.offT_id = d.off_type_id
                       LEFT JOIN tbl_day AS g ON g.day_id = e.offT_day_id
                       LEFT JOIN tbl_duty_hours AS h ON h.dutyH_id = c.assign_duty_hours_id
                       LEFT JOIN tbl_department AS j ON j.dept_id = e.offT_dept_id
                       LEFT JOIN tbl_building AS f ON f.build_id = j.dept_build_id
                       LEFT JOIN tbl_assignment_mode AS i ON i.assignment_id = c.assign_mode_id
                       LEFT JOIN tbl_supervisors_master AS k ON k.supM_id = e.offT_supM_id
                       WHERE k.supM_email = :supM_email";

        $stmtOffTSup = $conn->prepare($sqlOffTSup);
        $stmtOffTSup->bindParam(":supM_email", $supM_email);
        $stmtOffTSup->execute();
        $resultOffTSup = $stmtOffTSup->fetchAll(PDO::FETCH_ASSOC);

        foreach ($resultOffTSup as $row) {
            $filteredResult[] = [
                'stud_active_id' => $row['stud_active_id'],
                'Fullname' => $row['Fullname'],
                'stud_contactNumber' => $row['stud_contactNumber'],
                'stud_email' => $row['stud_email'],
                'dutyH_name' => $row['dutyH_name'],
                'build_name' => $row['build_name'],
                'day_name' => $row['day_name'],
                'assign_render_status' => $row['assign_render_status'],
                'assign_evaluation_status' => $row['assign_evaluation_status'],
                'dept_name' => $row['dept_name'],
                'assignment_name' => $row['assignment_name']
            ];
        }

        return json_encode($filteredResult);
    }


    function submitStudentFacilitatorEvaluation($json)
    {
        include "connection.php";

        $conn->beginTransaction();
        $json = json_decode($json, true);

        try {
            // Get the current active session_id
            $sessionSql = "SELECT session_id FROM tbl_academic_session WHERE session_status = 1 LIMIT 1";
            $sessionStmt = $conn->prepare($sessionSql);
            $sessionStmt->execute();
            $sessionResult = $sessionStmt->fetch(PDO::FETCH_ASSOC);

            if (!$sessionResult) {
                echo json_encode(["error" => "No active academic session found."]);
                $conn->rollBack();
                return;
            }

            $evaluation_sf_academic_session_id = $sessionResult['session_id'];

            $sql = "INSERT INTO tbl_evaluation_sf (
                evaluation_sf_assign_stud_id,
                evaluation_sf_total_perfomance,
                evaluation_sf_total_general_attributes,
                evaluation_sf_attendance,
                evaluation_sf_overall_score,
                evaluation_sf_supM_id,
                evaluation_sf_academic_session_id
            ) VALUES (
                :evaluation_sf_assign_stud_id,
                :evaluation_sf_total_perfomance,
                :evaluation_sf_total_general_attributes,
                :evaluation_sf_attendance,
                :evaluation_sf_overall_score,
                :evaluation_sf_supM_id,
                :evaluation_sf_academic_session_id
            )";

            $stmt = $conn->prepare($sql);
            $stmt->bindParam(":evaluation_sf_assign_stud_id", $json['evaluation_sf_assign_stud_id']);
            $stmt->bindParam(":evaluation_sf_total_perfomance", $json['evaluation_sf_total_perfomance']);
            $stmt->bindParam(":evaluation_sf_total_general_attributes", $json['evaluation_sf_total_general_attributes']);
            $stmt->bindParam(":evaluation_sf_attendance", $json['evaluation_sf_attendance']);
            $stmt->bindParam(":evaluation_sf_overall_score", $json['evaluation_sf_overall_score']);
            $stmt->bindParam(":evaluation_sf_supM_id", $json['evaluation_sf_supM_id']);
            $stmt->bindParam(":evaluation_sf_academic_session_id", $evaluation_sf_academic_session_id);

            if ($stmt->execute()) {
                // After successful insert, update status
                $update = $conn->prepare("UPDATE tbl_assign_scholars 
                                      SET assign_evaluation_status = 1  
                                      WHERE assign_stud_id = :assign_stud_id");
                $update->bindParam(':assign_stud_id', $json['evaluation_sf_assign_stud_id']);
                $update->execute();

                $conn->commit();
                echo json_encode(1);
                return;
            } else {
                $conn->rollBack();
                echo json_encode(0);
                return;
            }
        } catch (PDOException $e) {
            $conn->rollBack();
            echo json_encode(["error" => $e->getMessage()]);
            return;
        }
    }




    function submitStudentEvaluationOffice($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        $evaluation_office_supM_id = $json['evaluation_office_supM_id'];
        $evaluation_office_assign_stud_active_id = $json['evaluation_office_assign_stud_active_id'];
        $evaluation_office_assistant_score = $json['evaluation_office_assistant_score'];
        $evaluation_office_assistant_strengths = $json['evaluation_office_assistant_strengths'];
        $evaluation_office_assistant_weaknesses = $json['evaluation_office_assistant_weaknesses'];
        $evaluation_office_ratings = $json['evaluation_office_ratings'];

        // Get the current active session_id
        $sessionSql = "SELECT session_id FROM tbl_academic_session WHERE session_status = 1 LIMIT 1";
        $sessionStmt = $conn->prepare($sessionSql);
        $sessionStmt->execute();
        $sessionResult = $sessionStmt->fetch(PDO::FETCH_ASSOC);

        if (!$sessionResult) {
            echo json_encode(["error" => "No active academic session found."]);
            return;
        }

        $evaluation_office_academic_session_id = $sessionResult['session_id'];

        $sql = "INSERT INTO tbl_evaluation_office (
        evaluation_office_supM_id,
        evaluation_office_assign_stud_active_id,
        evaluation_office_assistant_score,
        evaluation_office_assistant_strengths,
        evaluation_office_assistant_weaknesses,
        evaluation_office_ratings,
        evaluation_office_academic_session_id
    ) VALUES (
        :supM_id,
        :assign_id,
        :score,
        :strengths,
        :weaknesses,
        :ratings,
        :academic_session_id
    )";

        $stmt = $conn->prepare($sql);
        $stmt->bindParam(':supM_id', $evaluation_office_supM_id);
        $stmt->bindParam(':assign_id', $evaluation_office_assign_stud_active_id);
        $stmt->bindParam(':score', $evaluation_office_assistant_score);
        $stmt->bindParam(':strengths', $evaluation_office_assistant_strengths);
        $stmt->bindParam(':weaknesses', $evaluation_office_assistant_weaknesses);
        $stmt->bindParam(':ratings', $evaluation_office_ratings);
        $stmt->bindParam(':academic_session_id', $evaluation_office_academic_session_id);

        if ($stmt->execute()) {
            if (floatval($evaluation_office_ratings) >= 2.5) {
                $update = $conn->prepare("UPDATE tbl_assign_scholars 
                                      SET assign_evaluation_status = 1 
                                      WHERE assign_stud_id = :assign_stud_id");
                $update->bindParam(':assign_stud_id', $evaluation_office_assign_stud_active_id);
                $update->execute();
            }
            echo json_encode(1);
        } else {
            echo json_encode(0);
        }
    }





    function getScholarAllAvailableSchedule($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        $sql = "SELECT * FROM tbl_ocr WHERE ocr_studActive_id = :ocr_studActive_id";

        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":ocr_studActive_id", $json["ocr_studActive_id"], PDO::PARAM_STR);
        $stmt->execute();
        return json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    function getAllSubjects()
    {
        include "connection.php";
        $sql = "SELECT a.sub_code, a.sub_descriptive_title, a.sub_section, a.sub_room, a.sub_time, b.day_name AS f2f_day, d.day_name AS rc_day, learning_name, a.sub_used
                FROM tbl_subjects AS a
                INNER JOIN tbl_day AS b ON b.day_id = a.sub_day_f2f_id
                INNER JOIN tbl_learning_modalities AS c ON c.learning_id = a.sub_learning_modalities_id
                INNER JOIN tbl_day AS d ON d.day_id = a.sub_day_rc_id
                WHERE a.sub_used = 1";
        $stmt = $conn->prepare($sql);
        $stmt->execute();
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return json_encode($result);
    }

    function updateScholarsProfile($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        $sql = "UPDATE tbl_scholars 
            SET stud_contactNumber = :stud_contactNumber, 
                stud_email = :stud_email";

        // ✅ Only update password if provided
        if (!empty($json["stud_password"])) {
            $hashedPassword = password_hash($json["stud_password"], PASSWORD_BCRYPT);
            $sql .= ", stud_password = :stud_password";
        }

        $sql .= " WHERE stud_id = :stud_id";

        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":stud_contactNumber", $json["stud_contactNumber"]);
        $stmt->bindParam(":stud_email", $json["stud_email"]);
        $stmt->bindParam(":stud_id", $json["stud_id"]);

        if (!empty($json["stud_password"])) {
            $stmt->bindParam(":stud_password", $hashedPassword);
        }

        if ($stmt->execute()) {
            return 1; // Success
        } else {
            return 0; // Fail
        }
    }



    function updatePassword($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        if (!isset($json["username"])) {
            return json_encode([
                "success" => false,
                "message" => "Missing username"
            ]);
        }

        $username = $json["username"];

        try {
            // 🔹 Student password update (stud_id OR stud_email)
            if (isset($json["stud_password"])) {
                $newPassword = $json["stud_password"];
                $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);

                // Check if student exists (id or email)
                $checkSql = "SELECT stud_id, stud_email 
                         FROM tbl_scholars 
                         WHERE stud_id = :username1 OR stud_email = :username2 
                         LIMIT 1";
                $checkStmt = $conn->prepare($checkSql);
                $checkStmt->bindParam(":username1", $username);
                $checkStmt->bindParam(":username2", $username);
                $checkStmt->execute();

                $student = $checkStmt->fetch(PDO::FETCH_ASSOC);

                if (!$student) {
                    return json_encode([
                        "success" => false,
                        "message" => "Student not found",
                        "username" => $username
                    ]);
                }

                // Update password
                $updateSql = "UPDATE tbl_scholars 
                          SET stud_password = :stud_password 
                          WHERE stud_id = :id";
                $updateStmt = $conn->prepare($updateSql);
                $updateStmt->bindParam(":stud_password", $hashedPassword);
                $updateStmt->bindParam(":id", $student["stud_id"]);
                $updateStmt->execute();

                if ($updateStmt->rowCount() > 0) {
                    return json_encode([
                        "success" => true,
                        "message" => "Student password updated successfully",
                        "username" => $student["stud_id"]
                    ]);
                } else {
                    return json_encode([
                        "success" => false,
                        "message" => "No changes made. Possibly same password or DB ignored update.",
                        "username" => $student["stud_id"]
                    ]);
                }
            }

            // 🔹 Advisor password update (supM_id OR supM_email)
            elseif (isset($json["supM_password"])) {
                $newPassword = $json["supM_password"];
                $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);

                // Check if advisor exists (id or email)
                $checkSql = "SELECT supM_id, supM_email 
                         FROM tbl_supervisors_master 
                         WHERE supM_id = :username1 OR supM_email = :username2 
                         LIMIT 1";
                $checkStmt = $conn->prepare($checkSql);
                $checkStmt->bindParam(":username1", $username);
                $checkStmt->bindParam(":username2", $username);
                $checkStmt->execute();

                $advisor = $checkStmt->fetch(PDO::FETCH_ASSOC);

                if (!$advisor) {
                    return json_encode([
                        "success" => false,
                        "message" => "Advisor not found",
                        "username" => $username
                    ]);
                }

                // Update password
                $updateSql = "UPDATE tbl_supervisors_master 
                          SET supM_password = :supM_password 
                          WHERE supM_id = :id";
                $updateStmt = $conn->prepare($updateSql);
                $updateStmt->bindParam(":supM_password", $hashedPassword);
                $updateStmt->bindParam(":id", $advisor["supM_id"]);
                $updateStmt->execute();

                if ($updateStmt->rowCount() > 0) {
                    return json_encode([
                        "success" => true,
                        "message" => "Advisor password updated successfully",
                        "username" => $advisor["supM_id"]
                    ]);
                } else {
                    return json_encode([
                        "success" => false,
                        "message" => "No changes made. Possibly same password or DB ignored update.",
                        "username" => $advisor["supM_id"]
                    ]);
                }
            }

            // 🔹 If neither password field is found
            return json_encode([
                "success" => false,
                "message" => "Invalid request. No password field found.",
                "username" => $username
            ]);
        } catch (Exception $e) {
            return json_encode([
                "success" => false,
                "message" => "Error updating password: " . $e->getMessage(),
                "username" => $username
            ]);
        }
    }


    function verifyAndUpdatePassword($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        // Fetch the stored password hash from the database
        $sql = "SELECT stud_password FROM tbl_scholars WHERE stud_id = :stud_id";
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":stud_id", $json["stud_id"]);
        $stmt->execute();

        $storedPasswordHash = $stmt->fetchColumn();

        // Check if the current password matches the stored hash
        if ($storedPasswordHash && password_verify($json["stud_currentPassword"], $storedPasswordHash)) {
            // Hash the new password securely using bcrypt
            $hashedPassword = password_hash($json["stud_password"], PASSWORD_DEFAULT);

            // Update the password
            $updateSql = "UPDATE tbl_scholars SET stud_password = :stud_password WHERE stud_id = :stud_id";
            $updateStmt = $conn->prepare($updateSql);
            $updateStmt->bindParam(":stud_password", $hashedPassword);
            $updateStmt->bindParam(":stud_id", $json["stud_id"]);

            $updateStmt->execute();
            return $updateStmt->rowCount() > 0 ? 1 : 0;
        } else {
            return 0; // Current password is incorrect
        }
    }

    function forgotPassword($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
    }


    function getRequestSchedule($json)
    {
        include("connection.php");

        // Ensure the data is decoded if it's raw JSON (assuming it's a POST request)
        if (is_string($json)) {
            $json = json_decode($json, true); // Decode to array if input is a JSON string
        }

        // Validate the JSON structure
        if (!isset($json['day_name']) || !isset($json['time_from']) || !isset($json['time_to'])) {
            return ['error' => 'Missing required fields'];
        }

        // Check types for day_name, time_from, and time_to
        if (!is_string($json['day_name']) || !is_string($json['time_from']) || !is_string($json['time_to'])) {
            return ['error' => 'Invalid input types'];
        }

        // Normalize the day name from Flutter (e.g., "Mon" -> "MON")
        $ocr_day = strtoupper($json["day_name"]);  // Convert to uppercase for DB comparison

        // Time sent from Flutter (e.g., "7:30 AM" and "9:00 AM")
        $time_from = $json["time_from"];  // Time as sent from Flutter
        $time_to = $json["time_to"];  // Time as sent from Flutter

        // Prepare the SQL query
        $sql = "SELECT sub_id, sub_code, sub_descriptive_title, sub_section, 
                       b.day_name AS F2F_Day, c.day_name AS RC_Day, sub_time, sub_room
                FROM tbl_subjects AS a
                INNER JOIN tbl_day AS b ON b.day_id = a.sub_day_f2f_id
                INNER JOIN tbl_day AS c ON c.day_id = a.sub_day_rc_id
                WHERE (b.day_name = :ocr_day OR c.day_name = :ocr_day) 
                  AND STR_TO_DATE(SUBSTRING_INDEX(sub_time, '-', 1), '%h:%i%p') <= STR_TO_DATE(:time_from, '%h:%i%p')
                  AND STR_TO_DATE(SUBSTRING_INDEX(sub_time, '-', -1), '%h:%i%p') >= STR_TO_DATE(:time_to, '%h:%i%p')
                  AND a.sub_used = 1";

        // Prepare the SQL statement
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":ocr_day", $ocr_day, PDO::PARAM_STR);
        $stmt->bindParam(":time_from", $time_from, PDO::PARAM_STR);
        $stmt->bindParam(":time_to", $time_to, PDO::PARAM_STR);

        // Execute the query
        $stmt->execute();

        // Fetch the results
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Return results or empty array if no results found
        return !empty($results) ? $results : 0;
    }

    function sendRequestSchedule($json)
    {
        include "connection.php";

        $json = json_decode($json, true);
        $sql = "INSERT INTO tbl_request_schedule (request_sched_stud_active_id, request_sched_subject_id) VALUES (:stud_active_id, :sub_id)";
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":stud_active_id", $json["stud_active_id"], PDO::PARAM_STR);
        $stmt->bindParam(":sub_id", $json["sub_id"], PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->rowCount() > 0 ? 1 : 0;
    }

    function scholarAssignedChecker($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        $sql = "SELECT COUNT(*) FROM tbl_assign_scholars WHERE assign_stud_id = :stud_active_id";
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":stud_active_id", $json["stud_active_id"], PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->rowCount() > 0 ? $stmt->fetch(PDO::FETCH_ASSOC) : 0;
    }

    function updateLoginAttempts($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        // Start a transaction
        $conn->beginTransaction();

        try {
            // Prepare the query to check for the user in both tbl_scholars and tbl_supervisors_master tables
            $sqlCheckUser = "SELECT * FROM tbl_scholars WHERE stud_id = :username OR stud_email = :username";
            $stmtCheckUser = $conn->prepare($sqlCheckUser);
            $stmtCheckUser->bindParam(":username", $json["username"], PDO::PARAM_STR);
            $stmtCheckUser->execute();

            // Check if the user is found in tbl_scholars
            if ($stmtCheckUser->rowCount() > 0) {
                // If found in scholars table, update the login_attempts
                $sql_update = "UPDATE tbl_scholars 
                               SET stud_login_attempts = :login_attempts 
                               WHERE stud_id = :username OR stud_email = :username";
                $stmt_update = $conn->prepare($sql_update);
                $stmt_update->bindParam(":login_attempts", $json["login_attempts"], PDO::PARAM_INT);
                $stmt_update->bindParam(":username", $json["username"], PDO::PARAM_STR);
                $stmt_update->execute();
            } else {
                // If not found in tbl_scholars, check in tbl_supervisors_master
                $sqlCheckSupervisor = "SELECT * FROM tbl_supervisors_master WHERE supM_id = :username OR supM_email = :username";
                $stmtCheckSupervisor = $conn->prepare($sqlCheckSupervisor);
                $stmtCheckSupervisor->bindParam(":username", $json["username"], PDO::PARAM_STR);
                $stmtCheckSupervisor->execute();

                // Check if the user is found in tbl_supervisors_master
                if ($stmtCheckSupervisor->rowCount() > 0) {
                    // If found in supervisors table, update the login_attempts
                    $sql_update = "UPDATE tbl_supervisors_master 
                                   SET supM_login_attempts = :login_attempts 
                                   WHERE supM_id = :username OR supM_email = :username";
                    $stmt_update = $conn->prepare($sql_update);
                    $stmt_update->bindParam(":login_attempts", $json["login_attempts"], PDO::PARAM_INT);
                    $stmt_update->bindParam(":username", $json["username"], PDO::PARAM_STR);
                    $stmt_update->execute();
                } else {
                    // If neither student nor supervisor is found
                    return json_encode(["error" => "User not found."]);
                }
            }

            // Commit the transaction if everything is successful
            $conn->commit();
            return json_encode(["success" => "Login attempts updated successfully."]);
        } catch (Exception $e) {
            // Rollback the transaction if an error occurs
            $conn->rollBack();
            return json_encode(["error" => "Error updating login attempts: " . $e->getMessage()]);
        }
    }

    // function getStudentProfile($json)
    // {
    //     include "connection.php";
    //     $json = json_decode($json, true);
    //     $sql = "SELECT * FROM tbl_scholars WHERE stud_id = :stud_id";
    //     $stmt = $conn->prepare($sql);
    //     $stmt->bindParam(":stud_id", $json["stud_id"], PDO::PARAM_STR);
    //     $stmt->execute();
    //     $result = $stmt->fetch(PDO::FETCH_ASSOC);
    //     return json_encode($result);
    // }
    function getStudentProfile($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        // Adjusting SQL query to include course and scholarship type
        $sql = "
        SELECT s.*, c.course_name, st.type_name
        FROM tbl_scholars s
        LEFT JOIN tbl_course c ON s.stud_course_id = c.course_id
        LEFT JOIN tbl_scholarship_type st ON s.stud_scholarship_id = st.type_id
        WHERE s.stud_id = :stud_id
    ";
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":stud_id", $json["stud_id"], PDO::PARAM_STR);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return json_encode($result);
    }

    function getSupervisorProfile($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        if (isset($json["supM_id"])) {
            // Search by ID
            $sql = "SELECT * FROM tbl_supervisors_master WHERE supM_id = :supM_id";
            $stmt = $conn->prepare($sql);
            $stmt->bindParam(":supM_id", $json["supM_id"], PDO::PARAM_INT);
        } elseif (isset($json["supM_email"])) {
            // Search by Email
            $sql = "SELECT * FROM tbl_supervisors_master WHERE supM_email = :supM_email";
            $stmt = $conn->prepare($sql);
            $stmt->bindParam(":supM_email", $json["supM_email"], PDO::PARAM_STR);
        } else {
            return json_encode([
                "success" => false,
                "message" => "Missing parameters"
            ]);
        }

        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($result) {
            return json_encode([
                "success" => true,
                "data" => $result
            ]);
        } else {
            return json_encode([
                "success" => false,
                "message" => "Supervisor not found"
            ]);
        }
    }

    function updateAdvisorProfile($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        $sql = "UPDATE tbl_supervisors_master SET supM_email = :supM_email, supM_contact = :supM_contact WHERE supM_id = :supM_id";
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":supM_email", $json["supM_email"], PDO::PARAM_STR);
        $stmt->bindParam(":supM_contact", $json["supM_contact"], PDO::PARAM_STR);
        $stmt->bindParam(":supM_id", $json["supM_id"], PDO::PARAM_STR);
        $stmt->execute();
        if ($stmt->execute()) {
            return 1; // Successfully updated
        } else {
            return 0; // Failed to update
        }
    }

    function verfityAndUpdateAdvisorPassword($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        $sql = "SELECT supM_password FROM tbl_supervisors_master WHERE supM_id = :supM_id";
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":supM_id", $json["supM_id"], PDO::PARAM_STR);
        $stmt->execute();

        $storedPasswordHash = $stmt->fetchColumn();

        // Check if the current password matches the stored hash
        if ($storedPasswordHash && password_verify($json["supM_currentPassword"], $storedPasswordHash)) {
            // Hash the new password securely using bcrypt
            $hashedPassword = password_hash($json["supM_password"], PASSWORD_DEFAULT);

            // Update the password
            $updateSql = "UPDATE tbl_scholars SET supM_password = :supM_password WHERE supM_id = :supM_id";
            $updateStmt = $conn->prepare($updateSql);
            $updateStmt->bindParam(":supM_password", $hashedPassword);
            $updateStmt->bindParam(":supM_id", $json["supM_id"]);

            $updateStmt->execute();
            return $updateStmt->rowCount() > 0 ? 1 : 0;
        } else {
            return 0; // Current password is incorrect
        }
    }

    function updateTwoFactorAuthenticationAdvisor($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        $sql = "UPDATE tbl_supervisors_master SET supM_authentication_status = :supM_authentication_status WHERE supM_id = :supM_id";
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":supM_authentication_status", $json["supM_authentication_status"], PDO::PARAM_STR);
        $stmt->bindParam(":supM_id", $json["supM_id"], PDO::PARAM_STR);
        $stmt->execute();
        if ($stmt->execute()) {
            return 1; // Successfully updated
        } else {
            return 0; // Failed to update
        }
    }
    function getSupervisorSubjects($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        $supM_id = $json['supM_id'];

        $sql = "SELECT sub_id, sub_code, sub_descriptive_title, sub_section, sub_time, sub_room
            FROM tbl_subjects
            WHERE sub_supM_id = :supM_id";

        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":supM_id", $supM_id);
        $stmt->execute();
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $subjects = [];
        foreach ($result as $row) {
            $subjects[] = [
                'sub_id' => $row['sub_id'],
                'sub_code' => $row['sub_code'],
                'sub_descriptive_title' => $row['sub_descriptive_title'],
                'sub_section' => $row['sub_section'],
                'sub_time' => $row['sub_time'],
                'sub_room' => $row['sub_room']
            ];
        }

        return json_encode($subjects);
    }

    // function sendEmail($json)
    // {
    //     include "send_email.php";
    //     // {"emailToSent":"xhifumine@gmail.com","emailSubject":"Kunwari MESSAGE","emailBody":"Kunwari message ni diri hehe <b>102345</b>"}
    //     $json = json_decode($json, true);

    //     // Set default email subject if not provided
    //     $emailSubject = isset($json['emailSubject']) ? $json['emailSubject'] : "Phinma-COC SMS";

    //     $sendEmail = new SendEmail();
    //     return $sendEmail->sendEmail($json['emailToSent'], $emailSubject, $json['emailBody']);
    // }

    //2FA LINE

    function updateTwoFactorAuthenticationStudent($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        $sql = "UPDATE tbl_scholars SET stud_authentication_status = :stud_authentication_status WHERE stud_id = :stud_id";
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":stud_authentication_status", $json["stud_authentication_status"], PDO::PARAM_STR);
        $stmt->bindParam(":stud_id", $json["stud_id"], PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->rowCount() > 0 ? 1 : 0;
    }

    function authenticationChecker($json)
    {
        include "connection.php";

        // Decode the JSON input
        $json = json_decode($json, true);

        // Prepare SQL query to fetch the scholar's authentication status
        $sql = "SELECT stud_authentication_status FROM tbl_scholars WHERE stud_id = :stud_id";
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":stud_id", $json["stud_id"], PDO::PARAM_STR);
        $stmt->execute();

        // Fetch the result
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        // Return only the stud_authentication_status in JSON format
        return json_encode(["stud_authentication_status" => $result['stud_authentication_status']]);
    }


    //ADMIN SIDE

    function getStudentDutyData()
    {
        include "connection.php";

        $sql = "
            SELECT 
                a.stud_id, 
                a.stud_name, 
                c.dutyH_name, 
                SUM(TIMESTAMPDIFF(HOUR, d.dtr_current_time_in, d.dtr_current_time_out)) AS total_rendered_hours,
                (180 - SUM(TIMESTAMPDIFF(HOUR, d.dtr_current_time_in, d.dtr_current_time_out))) AS remaining_hours
            FROM tbl_scholars AS a
            INNER JOIN tbl_assign_scholars AS b ON b.assign_stud_id = a.stud_id
            INNER JOIN tbl_duty_hours AS c ON c.dutyH_id = b.assign_duty_hours_id
            INNER JOIN tbl_dtr AS d ON d.dtr_assign_id = b.assign_id
            GROUP BY a.stud_id, a.stud_name, c.dutyH_name
        ";

        $stmt = $conn->prepare($sql);
        $stmt->execute();
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return json_encode($result);
    }

    function getActiveAndAssignedScholars()
    {
        include "connection.php";

        // Query to count active and assigned scholars
        $sql = "
        SELECT 
            COUNT(CASE WHEN b.assign_stud_id IS NOT NULL THEN 1 END) AS assigned_count,
            COUNT(*) AS total_count
        FROM tbl_activescholars AS a
        LEFT JOIN tbl_assign_scholars AS b ON b.assign_stud_id = a.stud_active_id";

        $stmt = $conn->prepare($sql);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        // Calculate percentages
        $total = $result['total_count'];
        $assignedPercentage = $total > 0 ? ($result['assigned_count'] / $total) * 100 : 0;
        $activePercentage = $total > 0 ? (($total - $result['assigned_count']) / $total) * 100 : 0;

        // Ensure proper JSON encoding
        echo json_encode([
            'assigned' => round($assignedPercentage, 2),
            'active' => round($activePercentage, 2),
        ]);
    }

    function getActiveAndRenewedScholars()
    {
        include "connection.php";

        // Updated SQL query to count assigned and renewal scholars
        $sql = "
    SELECT 
        COUNT(CASE WHEN b.renewal_assign_stud_active_id IS NOT NULL THEN 1 END) AS renewal_count,
        COUNT(*) AS total_count
    FROM tbl_assign_scholars AS a
    LEFT JOIN tbl_renewal AS b ON b.renewal_assign_stud_active_id = a.assign_stud_id";

        $stmt = $conn->prepare($sql);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        // Calculate percentages
        $total = $result['total_count'];
        $renewalPercentage = $total > 0 ? ($result['renewal_count'] / $total) * 100 : 0;
        $assignedPercentage = $total > 0 ? (($total - $result['renewal_count']) / $total) * 100 : 0;

        // Ensure proper JSON encoding
        echo json_encode([
            'renewal' => round($renewalPercentage, 2),  // Renewal scholars percentage
            'assigned' => round($assignedPercentage, 2), // Assigned scholars percentage
        ]);
    }
    function getNearlyFinishedandFinishedScholar()
    {
        include "connection.php";

        // SQL query to get the time_in and time_out values
        $sql = "
    SELECT 
        stud_active_id, 
        assign_stud_id, 
        dtr_assign_stud_id, 
        c.dtr_current_time_in, 
        c.dtr_current_time_out
    FROM tbl_activescholars AS a
    LEFT JOIN tbl_assign_scholars AS b ON b.assign_stud_id = a.stud_active_id
    LEFT JOIN tbl_dtr AS c ON c.dtr_assign_stud_id = b.assign_stud_id";

        // Execute the query
        $stmt = $conn->prepare($sql);
        $stmt->execute();
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Variables to count the number of nearly finished and finished scholars
        $finishedCount = 0;
        $nearlyFinishedCount = 0;
        $totalCount = 0;

        // Loop through the results and calculate the time difference
        foreach ($results as $row) {
            $totalCount++;

            // Get the time_in and time_out as DateTime objects
            $timeIn = new DateTime($row['dtr_current_time_in']);
            $timeOut = new DateTime($row['dtr_current_time_out']);

            // Calculate the difference in minutes
            $interval = $timeIn->diff($timeOut);
            $workedMinutes = ($interval->h * 60) + $interval->i; // Convert hours to minutes and add the minutes

            // Check if the scholar is "Finished" or "Nearly Finished"
            if ($workedMinutes >= 180 && $workedMinutes >= 90) {
                $finishedCount++;
            } elseif ($workedMinutes < 180) {
                $nearlyFinishedCount++;
            }
        }

        // Calculate percentages for Finished and Nearly Finished scholars
        $finishedPercentage = $totalCount > 0 ? ($finishedCount / $totalCount) * 100 : 0;
        $nearlyFinishedPercentage = $totalCount > 0 ? ($nearlyFinishedCount / $totalCount) * 100 : 0;

        // Return the result as a JSON object
        echo json_encode([
            'finished' => round($finishedPercentage, 2),        // Percentage of finished scholars
            'nearlyFinished' => round($nearlyFinishedPercentage, 2), // Percentage of nearly finished scholars
        ]);
    }

    function getAllStudentFacilitator()
    {
        include "connection.php";

        $sql = "SELECT 
                c.assign_stud_id, 
                a.stud_name, 
                d.dutyH_name, 
                f.sub_room, 
                g.supM_name, 
                c.assign_render_status, 
                c.assign_evaluation_status, 
                SUM(TIMESTAMPDIFF(HOUR, h.dtr_current_time_in, h.dtr_current_time_out)) AS total_rendered_hours,
                (180 - SUM(TIMESTAMPDIFF(HOUR, h.dtr_current_time_in, h.dtr_current_time_out))) AS remaining_hours
            FROM 
                tbl_scholars AS a
            INNER JOIN 
                tbl_activescholars AS b ON b.stud_active_id = a.stud_id
            INNER JOIN 
                tbl_assign_scholars AS c ON c.assign_stud_id = b.stud_active_id
            INNER JOIN 
                tbl_duty_hours AS d ON d.dutyH_id = c.assign_duty_hours_id
            INNER JOIN 
                tbl_office_master AS e ON e.off_id = c.assign_office_id
            INNER JOIN 
                tbl_subjects AS f ON f.sub_id = e.off_subject_id
            INNER JOIN 
                tbl_supervisors_master AS g ON g.supM_id = f.sub_supM_id
            LEFT JOIN 
                tbl_dtr AS h ON h.dtr_assign_stud_id = c.assign_stud_id
            GROUP BY 
                c.assign_stud_id, 
                a.stud_name, 
                d.dutyH_name, 
                f.sub_room, 
                g.supM_name, 
                c.assign_render_status, 
                c.assign_evaluation_status;
            ";
        $stmt = $conn->prepare($sql);
        $stmt->execute();
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return json_encode($result);
    }
    function getAllOfficeScholar()
    {
        include "connection.php";

        $sql = "SELECT 
                a.assign_stud_id, 
                c.stud_name, 
                d.dutyH_name, 
                h.build_name, 
                i.supM_name, 
                a.assign_render_status, 
                a.assign_evaluation_status, 
                SUM(TIMESTAMPDIFF(HOUR, j.dtr_current_time_in, j.dtr_current_time_out)) AS total_rendered_hours,
                (180 - SUM(TIMESTAMPDIFF(HOUR, j.dtr_current_time_in, j.dtr_current_time_out))) AS remaining_hours
            FROM 
                tbl_assign_scholars AS a
            LEFT JOIN 
                tbl_activescholars AS b ON b.stud_active_id = a.assign_stud_id
            INNER JOIN 
                tbl_scholars AS c ON c.stud_id = b.stud_active_id
            INNER JOIN 
                tbl_duty_hours AS d ON d.dutyH_id = a.assign_duty_hours_id
            INNER JOIN 
                tbl_office_master AS e ON e.off_id = a.assign_office_id
            INNER JOIN 
                tbl_office_type AS f ON f.offT_id = e.off_type_id
            INNER JOIN 
                tbl_department AS g ON g.dept_id = f.offT_dept_id
            INNER JOIN 
                tbl_building AS h ON h.build_id = g.dept_build_id
            INNER JOIN 
                tbl_supervisors_master AS i ON i.supM_id = f.offT_supM_id
            INNER JOIN 
                tbl_dtr AS j ON j.dtr_assign_stud_id = a.assign_stud_id
            GROUP BY 
                a.assign_stud_id, 
                c.stud_name, 
                d.dutyH_name, 
                h.build_name, 
                i.supM_name, 
                a.assign_render_status, 
                a.assign_evaluation_status;
            ";
        $stmt = $conn->prepare($sql);
        $stmt->execute();
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return json_encode($result);
    }

    function getRequestedSchedule()
    {
        include "connection.php";
        $sql = "SELECT request_sched_id, request_sched_stud_active_id, sub_code, request_sched_status
                FROM tbl_request_schedule AS a
                INNER JOIN tbl_subjects AS b ON b.sub_id = a.request_sched_subject_id";
        $stmt = $conn->prepare($sql);
        $stmt->execute();
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return json_encode($result);
    }

    function updateRequestedScheduleStatusAndAddFacilitator($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        try {
            // Begin a transaction to ensure atomicity
            $conn->beginTransaction();

            // Update the request_sched_status
            $sql = "UPDATE tbl_request_schedule SET request_sched_status = :request_sched_status WHERE request_sched_id = :request_sched_id";
            $stmt = $conn->prepare($sql);
            $stmt->bindParam(':request_sched_id', $json["request_sched_id"], PDO::PARAM_INT);
            $stmt->bindParam(":request_sched_status", $json["request_sched_status"], PDO::PARAM_INT);
            $stmt->execute();

            // If the status was updated to 1, proceed with adding the student facilitator
            if ($json["request_sched_status"] == 1) {
                // Step 1: Get the assign_stud_id and off_subject_id from tbl_request_schedule
                $sql = "SELECT request_sched_stud_active_id, request_sched_subject_id FROM tbl_request_schedule WHERE request_sched_id = :request_sched_id";
                $stmt = $conn->prepare($sql);
                $stmt->bindParam(":request_sched_id", $json["request_sched_id"]);
                $stmt->execute();
                $result = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$result) {
                    throw new Exception("No matching record found in tbl_request_schedule for request_sched_id: " . $json["request_sched_id"]);
                }

                $assignStudId = $result["request_sched_stud_active_id"];
                $offSubjectId = $result["request_sched_subject_id"];

                // Step 2: Get session_name from tbl_academic_session and tbl_activescholars based on stud_active_id
                $sql = "
                    SELECT session_name
                    FROM tbl_academic_session AS a
                    INNER JOIN tbl_activescholars AS b ON b.stud_active_academic_session_id = a.session_id
                    WHERE b.stud_active_id = :request_sched_stud_active_id
                ";
                $stmt = $conn->prepare($sql);
                $stmt->bindParam(":request_sched_stud_active_id", $assignStudId, PDO::PARAM_INT);
                $stmt->execute();
                $result = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$result) {
                    throw new Exception("No matching session_name found for stud_active_id: " . $assignStudId);
                }

                $sessionName = $result["session_name"];

                // Step 3: Get the session_id from tbl_academic_session using session_name
                $sql = "SELECT session_id FROM tbl_academic_session WHERE session_name = :session_name";
                $stmt = $conn->prepare($sql);
                $stmt->bindParam(":session_name", $sessionName);
                $stmt->execute();
                $result = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$result) {
                    throw new Exception("No matching record found in tbl_academic_session for session_name: " . $sessionName);
                }
                $assignSessionId = $result["session_id"];

                // Step 4: Get the assignment_id from tbl_assignment_mode using the assignment_name passed from React
                $assignmentName = $json["assignment_name"];  // From React
                $sql = "SELECT assignment_id FROM tbl_assignment_mode WHERE assignment_name = :assignment_name";
                $stmt = $conn->prepare($sql);
                $stmt->bindParam(":assignment_name", $assignmentName);
                $stmt->execute();
                $result = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$result) {
                    throw new Exception("No matching record found in tbl_assignment_mode for assignment_name: " . $assignmentName);
                }
                $assignModeId = $result["assignment_id"];

                // Step 5: Get the dutyH_id from tbl_duty_hours using the dutyH_name passed from React
                $dutyHName = $json["dutyH_name"];  // From React
                $sql = "SELECT dutyH_id FROM tbl_duty_hours WHERE dutyH_name = :dutyH_name";
                $stmt = $conn->prepare($sql);
                $stmt->bindParam(":dutyH_name", $dutyHName);
                $stmt->execute();
                $result = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$result) {
                    throw new Exception("No matching record found in tbl_duty_hours for dutyH_name: " . $dutyHName);
                }
                $assignDutyHoursId = $result["dutyH_id"];

                // Step 6: Insert into tbl_office_master and get the off_id (needed for assign_office_id)
                $sql = "INSERT INTO tbl_office_master (off_subject_id) VALUES (:off_subject_id)";
                $stmt = $conn->prepare($sql);
                $stmt->bindParam(":off_subject_id", $offSubjectId);
                $stmt->execute();
                $offId = $conn->lastInsertId();  // Get the last inserted off_id

                if (!$offId) {
                    throw new Exception("Failed to retrieve off_id after inserting into tbl_office_master.");
                }

                // Step 7: Insert into tbl_assign_scholars with retrieved values including assign_office_id
                $sql = "INSERT INTO tbl_assign_scholars (assign_stud_id, assign_duty_hours_id, assign_office_id, assign_mode_id, assign_session_id)
                        VALUES (:assign_stud_id, :assign_duty_hours_id, :assign_office_id, :assign_mode_id, :assign_session_id)";
                $stmt = $conn->prepare($sql);
                $stmt->bindParam(":assign_stud_id", $assignStudId);
                $stmt->bindParam(":assign_duty_hours_id", $assignDutyHoursId);
                $stmt->bindParam(":assign_office_id", $offId);  // This is the off_id from the last inserted record
                $stmt->bindParam(":assign_mode_id", $assignModeId);
                $stmt->bindParam(":assign_session_id", $assignSessionId);
                $stmt->execute();

                // Step 8: Update tbl_subjects to set sub_used = 1 for the given subject
                $sql = "UPDATE tbl_subjects SET sub_used = 0 WHERE sub_id = :sub_id";
                $stmt = $conn->prepare($sql);
                $stmt->bindParam(":sub_id", $offSubjectId, PDO::PARAM_INT);
                $stmt->execute();
            }

            // Commit the transaction
            $conn->commit();
            return 1; // Successful update and facilitator addition if applicable
        } catch (Exception $e) {
            // Rollback if any error occurs
            $conn->rollBack();
            return "Error: " . $e->getMessage(); // Return the error message
        }
    }

    function getStudentRemainingHours($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        $sql = "
        SELECT 
            (
                IFNULL((
                    SELECT SUM(TIMESTAMPDIFF(HOUR, dtr_current_time_in, dtr_current_time_out))
                    FROM tbl_dtr
                    WHERE dtr_assign_stud_id = b.assign_stud_id
                ), 0)
                +
                IFNULL((
                    SELECT SUM(ABS(adj_hours))
                    FROM tbl_adjustment
                    WHERE adj_student_id = b.assign_stud_id
                ), 0)
            ) AS TotalRenderedHours,

            i.dutyH_name AS TotalDutyHours,
            d.stud_name AS StudentFullname,

            CASE 
                WHEN i.dutyH_name IS NULL THEN NULL
                ELSE GREATEST(
                    i.dutyH_name - (
                        IFNULL((
                            SELECT SUM(TIMESTAMPDIFF(HOUR, dtr_current_time_in, dtr_current_time_out))
                            FROM tbl_dtr
                            WHERE dtr_assign_stud_id = b.assign_stud_id
                        ), 0)
                        +
                        IFNULL((
                            SELECT SUM(ABS(adj_hours))
                            FROM tbl_adjustment
                            WHERE adj_student_id = b.assign_stud_id
                        ), 0)
                    ), 
                    0
                )
            END AS RemainingHours
        FROM tbl_activescholars AS c
        INNER JOIN tbl_scholars AS d 
            ON d.stud_id = c.stud_active_id
        LEFT JOIN tbl_assign_scholars AS b 
            ON b.assign_stud_id = c.stud_active_id
        LEFT JOIN tbl_duty_hours AS i 
            ON i.dutyH_id = b.assign_duty_hours_id
        WHERE c.stud_active_id = :stud_active_id
        LIMIT 1
    ";

        $stmt = $conn->prepare($sql);
        $stmt->bindParam(':stud_active_id', $json['stud_active_id']);
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($result) {
            // Status update logic using only rendered vs required
            if (
                !is_null($result['TotalDutyHours']) &&
                floatval($result['TotalRenderedHours']) >= floatval($result['TotalDutyHours'])
            ) {
                $updateSql = "
        UPDATE tbl_assign_scholars
        SET assign_render_status = 1
        WHERE assign_stud_id = :stud_active_id
    ";
                $updateStmt = $conn->prepare($updateSql);
                $updateStmt->bindParam(':stud_active_id', $json['stud_active_id']);
                $updateStmt->execute();
            }

            // Add renewal-aware UI fields
            $evalSql = "SELECT assign_evaluation_status FROM tbl_assign_scholars WHERE assign_stud_id = :stud_active_id LIMIT 1";
            $evalStmt = $conn->prepare($evalSql);
            $evalStmt->bindParam(':stud_active_id', $json['stud_active_id']);
            $evalStmt->execute();
            $evalRow = $evalStmt->fetch(PDO::FETCH_ASSOC);
            $evaluationDone = $evalRow ? intval($evalRow['assign_evaluation_status']) === 1 : 0;

            $sessionId = null;
            try {
                $activeStmt = $conn->query("SELECT session_id FROM tbl_academic_session WHERE session_status = 1 LIMIT 1");
                $activeRow = $activeStmt->fetch(PDO::FETCH_ASSOC);
                $sessionId = $activeRow ? intval($activeRow['session_id']) : null;
            } catch (Exception $e) {
                $sessionId = null;
            }

            $renewalRow = null;
            if ($sessionId !== null) {
                $renewalSql = "SELECT a.renewal_id, a.renewal_renew_status_id, a.renewal_status_adm_id, a.renewal_created_at, b.renewal_status_name, c.adm_name
                                FROM tbl_renewal AS a
                                LEFT JOIN tbl_renewal_status AS b ON b.renewal_status_id = a.renewal_renew_status_id
                                LEFT JOIN tbl_admin AS c ON c.adm_id = a.renewal_status_adm_id
                                WHERE a.renewal_assign_stud_active_id = :stud_active_id AND a.renewal_academic_session_id = :session_id
                                ORDER BY a.renewal_id DESC LIMIT 1";
                $renewalStmt = $conn->prepare($renewalSql);
                $renewalStmt->bindParam(':stud_active_id', $json['stud_active_id']);
                $renewalStmt->bindParam(':session_id', $sessionId);
                $renewalStmt->execute();
                $renewalRow = $renewalStmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!$renewalRow) {
                $renewalSql = "SELECT a.renewal_id, a.renewal_renew_status_id, a.renewal_status_adm_id, a.renewal_created_at, b.renewal_status_name, c.adm_name
                                FROM tbl_renewal AS a
                                LEFT JOIN tbl_renewal_status AS b ON b.renewal_status_id = a.renewal_renew_status_id
                                LEFT JOIN tbl_admin AS c ON c.adm_id = a.renewal_status_adm_id
                                WHERE a.renewal_assign_stud_active_id = :stud_active_id
                                ORDER BY a.renewal_id DESC LIMIT 1";
                $renewalStmt = $conn->prepare($renewalSql);
                $renewalStmt->bindParam(':stud_active_id', $json['stud_active_id']);
                $renewalStmt->execute();
                $renewalRow = $renewalStmt->fetch(PDO::FETCH_ASSOC);
            }

            $uiMode = "bar";
            $statusText = "";
            $certificate = null;

            if ($evaluationDone && (!$renewalRow || intval($renewalRow['renewal_renew_status_id']) === 0)) {
                $uiMode = "text";
                $statusText = "Waiting for your renewal approval";
            }
            if ($renewalRow && intval($renewalRow['renewal_renew_status_id']) === 1) {
                $uiMode = "text";
                $statusText = "Your renewal is approved";
                $certificate = [
                    "approval_status" => $renewalRow['renewal_status_name'] ?? "Approved",
                    "approved_by_name" => $renewalRow['adm_name'] ?? null,
                    "approved_on" => $renewalRow['renewal_created_at'] ?? null
                ];
            }

            $result['ui_mode'] = $uiMode;
            $result['status_text'] = $statusText;
            $result['certificate'] = $certificate;

            // Enrich for certificate details: program+year, scholarship, session
            // Course and scholarship
            try {
                $studStmt = $conn->prepare("SELECT stud_course_id, stud_scholarship_id FROM tbl_scholars WHERE stud_id = :sid LIMIT 1");
                $studStmt->bindParam(':sid', $json['stud_active_id']);
                $studStmt->execute();
                $studRow = $studStmt->fetch(PDO::FETCH_ASSOC);

                $courseName = null;
                if ($studRow && !empty($studRow['stud_course_id'])) {
                    $cStmt = $conn->prepare("SELECT course_name FROM tbl_course WHERE course_id = :id LIMIT 1");
                    $cStmt->bindParam(':id', $studRow['stud_course_id']);
                    $cStmt->execute();
                    $cRow = $cStmt->fetch(PDO::FETCH_ASSOC);
                    $courseName = $cRow ? $cRow['course_name'] : null;
                }

                $scholarshipName = null;
                if ($studRow && !empty($studRow['stud_scholarship_id'])) {
                    $sStmt = $conn->prepare("SELECT type_name FROM tbl_scholarship_type WHERE type_id = :id LIMIT 1");
                    $sStmt->bindParam(':id', $studRow['stud_scholarship_id']);
                    $sStmt->execute();
                    $sRow = $sStmt->fetch(PDO::FETCH_ASSOC);
                    $scholarshipName = $sRow ? $sRow['type_name'] : null;
                }

                // Year label
                $yearName = null;
                $yStmt = $conn->prepare("SELECT y.year_name FROM tbl_activescholars a LEFT JOIN tbl_year y ON y.year_id = a.stud_active_year_id WHERE a.stud_active_id = :sid LIMIT 1");
                $yStmt->bindParam(':sid', $json['stud_active_id']);
                $yStmt->execute();
                $yRow = $yStmt->fetch(PDO::FETCH_ASSOC);
                $yearName = $yRow ? $yRow['year_name'] : null;

                // Active session name
                $sessionName = null;
                if ($sessionId !== null) {
                    $snStmt = $conn->prepare("SELECT session_name FROM tbl_academic_session WHERE session_id = :sid LIMIT 1");
                    $snStmt->bindParam(':sid', $sessionId);
                    $snStmt->execute();
                    $snRow = $snStmt->fetch(PDO::FETCH_ASSOC);
                    $sessionName = $snRow ? $snRow['session_name'] : null;
                }

                $result['program_and_year'] = trim((string)($courseName ?? '')) . (isset($yearName) && $yearName ? ' ' . $yearName : '');
                $result['scholarship_name'] = $scholarshipName;
                $result['session_name'] = $sessionName;
            } catch (Exception $e) {
                // silently ignore enrichment errors
            }

            return json_encode($result);
        } else {
            // Fallback: get student name from tbl_scholars if not in other tables
            $nameSql = "SELECT stud_name FROM tbl_scholars WHERE stud_id = :stud_active_id LIMIT 1";
            $nameStmt = $conn->prepare($nameSql);
            $nameStmt->bindParam(':stud_active_id', $json['stud_active_id']);
            $nameStmt->execute();
            $nameRow = $nameStmt->fetch(PDO::FETCH_ASSOC);
            $studentName = $nameRow ? $nameRow['stud_name'] : "Unknown Student";

            return json_encode([
                "TotalRenderedHours" => 0,
                "TotalDutyHours" => null,
                "RemainingHours" => null,
                "StudentFullname" => $studentName
            ]);
        }
    }



    function getStudentComplaints($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        $sql = "SELECT COUNT(*) AS complaint_count FROM tbl_complaints WHERE comp_student_id = :stud_active_id";
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(':stud_active_id', $json['stud_active_id']);
        $stmt->execute();

        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return json_encode($result);
    }

    //freshmen
    function getTotalReferrals($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        $sql = "SELECT 
                (SELECT COUNT(*) 
                 FROM tbl_freshmen_refferal 
                 WHERE freshmen_ref_scholar_id = :stud_active_id) AS total_referrals,
                (SELECT stud_name 
                 FROM tbl_scholars 
                 WHERE stud_id = :stud_active_id 
                 LIMIT 1) AS FreshmenName";

        $stmt = $conn->prepare($sql);
        $stmt->bindParam(':stud_active_id', $json['stud_active_id']);
        $stmt->execute();

        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return json_encode($result);
    }


    function getAllReferrals($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        $sql = "SELECT 
                    a.freshmen_ref_firstname,
                    a.freshmen_ref_middle_name,
                    a.freshmen_ref_lastname
                FROM tbl_freshmen_refferal AS a
                INNER JOIN tbl_activescholars AS b ON b.stud_active_id = a.freshmen_ref_scholar_id
                INNER JOIN tbl_scholars AS c ON c.stud_id = b.stud_active_id
                WHERE a.freshmen_ref_scholar_id = :stud_active_id";

        $stmt = $conn->prepare($sql);
        $stmt->bindParam(':stud_active_id', $json['stud_active_id']);
        $stmt->execute();

        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return json_encode($results);
    }

    function addFreshmenReferral($json)
    {
        include "connection.php";
        $data = json_decode($json, true);

        try {
            // Step 1: Get active session ID
            $sessionQuery = "SELECT session_id FROM tbl_academic_session WHERE session_status = 1 LIMIT 1";
            $sessionResult = $conn->query($sessionQuery);
            $sessionRow = $sessionResult->fetch(PDO::FETCH_ASSOC);

            if (!$sessionRow) {
                throw new Exception("No active academic session found.");
            }

            $activeSessionId = $sessionRow['session_id'];

            // Step 2: Prepare insert with session ID
            $sql = "INSERT INTO tbl_freshmen_refferal (
                freshmen_ref_scholar_id,
                freshmen_ref_lastname,
                freshmen_ref_firstname,
                freshmen_ref_middle_name,
                freshmen_ref_contact_number,
                freshmen_ref_email_add,
                freshmen_ref_address,
                freshmen_ref_shs_school,
                freshmen_ref_academic_session_id
            ) VALUES (
                :freshmen_ref_scholar_id,
                :freshmen_ref_lastname,
                :freshmen_ref_firstname,
                :freshmen_ref_middle_name,
                :freshmen_ref_contact_number,
                :freshmen_ref_email_add,
                :freshmen_ref_address,
                :freshmen_ref_shs_school,
                :freshmen_ref_academic_session_id
            )";

            $stmt = $conn->prepare($sql);
            $stmt->bindParam(':freshmen_ref_scholar_id', $data['freshmen_ref_scholar_id']);
            $stmt->bindParam(':freshmen_ref_lastname', $data['freshmen_ref_lastname']);
            $stmt->bindParam(':freshmen_ref_firstname', $data['freshmen_ref_firstname']);
            $stmt->bindParam(':freshmen_ref_middle_name', $data['freshmen_ref_middle_name']);
            $stmt->bindParam(':freshmen_ref_contact_number', $data['freshmen_ref_contact_number']);
            $stmt->bindParam(':freshmen_ref_email_add', $data['freshmen_ref_email_add']);
            $stmt->bindParam(':freshmen_ref_address', $data['freshmen_ref_address']);
            $stmt->bindParam(':freshmen_ref_shs_school', $data['freshmen_ref_shs_school']);
            $stmt->bindParam(':freshmen_ref_academic_session_id', $activeSessionId);

            if ($stmt->execute()) {
                return 1;
            } else {
                return 0;
            }
        } catch (PDOException $e) {
            return $e->getMessage(); // more readable error
        } catch (Exception $e) {
            return $e->getMessage();
        }
    }

    function addScholarSchedule($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        // Check if 'ocr' key exists in the JSON
        if (!isset($json['ocr']) || empty($json['ocr'])) {
            return "Error: 'ocr' data is missing or empty.";
        }

        try {
            // Begin transaction
            $conn->beginTransaction();

            // Prepare the SQL query to check if ocr_studActive_id exists in tbl_activescholars
            $activeScholarQuery = "SELECT stud_active_id FROM tbl_activescholars WHERE stud_active_id = :stud_active_id";
            $activeScholarStmt = $conn->prepare($activeScholarQuery);

            // Prepare the SQL query to fetch session_id from session_name
            $sessionQuery = "SELECT session_id FROM tbl_academic_session WHERE session_name = :session_name";
            $sessionStmt = $conn->prepare($sessionQuery);

            // Prepare the SQL query to insert OCR data
            $insertQuery = "INSERT INTO tbl_ocr (ocr_studActive_id, ocr_academic_session_id, ocr_day, ocr_schedule_time_from, ocr_schedule_time_to) 
                            VALUES (:ocr_studActive_id, :ocr_academic_session_id, :ocr_day, :ocr_schedule_time_from, :ocr_schedule_time_to)";
            $insertStmt = $conn->prepare($insertQuery);

            foreach ($json['ocr'] as $ocr) {
                // Check if ocr_studActive_id exists in tbl_activescholars
                $activeScholarStmt->bindParam(":stud_active_id", $ocr['ocr_studActive_id'], PDO::PARAM_STR);
                $activeScholarStmt->execute();
                $activeScholarRow = $activeScholarStmt->fetch(PDO::FETCH_ASSOC);

                if (!$activeScholarRow) {
                    // Rollback the transaction and return an error message if ocr_studActive_id is not found
                    $conn->rollBack();
                    return "The student with ID " . $ocr['ocr_studActive_id'] . " is not found in the database.";
                }

                // Fetch session_id using session_name
                $sessionStmt->bindParam(":session_name", $ocr['ocr_academic_session_id'], PDO::PARAM_STR);
                $sessionStmt->execute();
                $sessionRow = $sessionStmt->fetch(PDO::FETCH_ASSOC);

                // Check if a matching session_id was found
                if (!$sessionRow) {
                    // Rollback the transaction and return an error if no matching session_id is found
                    $conn->rollBack();
                    return "No matching session_id found for session_name: " . $ocr['ocr_academic_session_id'];
                }
                $sessionId = $sessionRow['session_id'];

                // Bind parameters for the insert query
                $insertStmt->bindParam(":ocr_studActive_id", $ocr['ocr_studActive_id'], PDO::PARAM_STR);
                $insertStmt->bindParam(":ocr_academic_session_id", $sessionId, PDO::PARAM_INT);
                $insertStmt->bindParam(":ocr_day", $ocr['ocr_day'], PDO::PARAM_STR);
                $insertStmt->bindParam(":ocr_schedule_time_from", $ocr['ocr_schedule_time_from'], PDO::PARAM_STR);
                $insertStmt->bindParam(":ocr_schedule_time_to", $ocr['ocr_schedule_time_to'], PDO::PARAM_STR);

                // Execute the insert query
                $insertStmt->execute();
            }

            // Commit the transaction if all operations succeed
            $conn->commit();

            // Return the number of affected rows
            return $insertStmt->rowCount() > 0 ? "Schedule added successfully" : "No rows were inserted.";
        } catch (PDOException $e) {
            // Rollback the transaction in case of any exception
            $conn->rollBack();
            return "Error: " . $e->getMessage();
        }
    }

    function getEvaluationOfficeQuestions()
    {
        include "connection.php";
        $sql = "SELECT * FROM tbl_evaluation_office_questions WHERE evaluation_office_questions_active_status = 1";
        $stmt = $conn->prepare($sql);
        $stmt->execute();
        return json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    }
    function getEvaluationSfQuestions()
    {
        include "connection.php";
        $sql = "SELECT a.*, b.evaluation_sf_questions_types_names
        FROM tbl_evaluation_sf_questions AS a
        INNER JOIN tbl_evaluation_sf_questions_types AS b ON b.evaluation_sf_questions_types_id = a.tbl_evaluation_sf_questions_types_id
        WHERE evaluation_sf_questions_active_status = 1";
        $stmt = $conn->prepare($sql);
        $stmt->execute();
        return json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    }
    function addScholarHourDeduction($json)
    {
        try {
            ob_start(); // Suppress any HTML output
            include "connection.php";
            
            $json = json_decode($json, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return json_encode(["status" => "error", "error" => "Invalid JSON format"]);
            }

            // Debug: Log the received data
            error_log("Received JSON data: " . print_r($json, true));
            
            // Validate required fields with detailed error reporting
            $missing_fields = [];
            if (empty($json['adj_student_id'])) $missing_fields[] = 'adj_student_id';
            if (empty($json['adj_supervisor_id'])) $missing_fields[] = 'adj_supervisor_id';
            if (empty($json['adj_reason'])) $missing_fields[] = 'adj_reason';
            if (empty($json['adj_hours'])) $missing_fields[] = 'adj_hours';
            if (empty($json['adj_date'])) $missing_fields[] = 'adj_date';
            
            if (!empty($missing_fields)) {
                return json_encode([
                    "status" => "error", 
                    "error" => "Missing fields: " . implode(', ', $missing_fields),
                    "received_data" => $json
                ]);
            }

            $adj_student_id = trim($json['adj_student_id']);
            $adj_supervisor_id = trim($json['adj_supervisor_id']);
            $adj_reason = trim($json['adj_reason']);
            $adj_hours = floatval($json['adj_hours']); // supports decimal like -0.5
            $adj_date = trim($json['adj_date']); // expecting format 'YYYY-MM-DD'

            // Handle supervisor ID - could be email or numeric ID
            if (!is_numeric($adj_supervisor_id)) {
                // If it's an email, look up the supervisor ID from the database
                $supervisorQuery = "SELECT supM_id FROM tbl_supervisors_master WHERE supM_email = :email LIMIT 1";
                $supervisorStmt = $conn->prepare($supervisorQuery);
                $supervisorStmt->bindParam(':email', $adj_supervisor_id);
                $supervisorStmt->execute();
                $supervisorResult = $supervisorStmt->fetch(PDO::FETCH_ASSOC);
                
                if (!$supervisorResult) {
                    return json_encode(["status" => "error", "error" => "Supervisor not found with email: " . $adj_supervisor_id]);
                }
                
                $adj_supervisor_id = $supervisorResult['supM_id'];
            } else {
                // Convert to integer if it's already numeric
                $adj_supervisor_id = (int)$adj_supervisor_id;
            }

            // Validate that the student is assigned to this supervisor
            $validateStudentQuery = "
            SELECT a.assign_stud_id
            FROM tbl_assign_scholars AS a
            LEFT JOIN tbl_office_master AS b ON b.off_id = a.assign_office_id
            LEFT JOIN tbl_subjects AS c ON c.sub_id = b.off_subject_id
            LEFT JOIN tbl_office_type AS ot ON ot.offT_id = b.off_type_id
            LEFT JOIN tbl_supervisors_master AS sm_subj ON sm_subj.supM_id = c.sub_supM_id
            LEFT JOIN tbl_supervisors_master AS sm_type ON sm_type.supM_id = ot.offT_supM_id
            WHERE a.assign_stud_id = :student_id
              AND (:supervisor_id1 = sm_subj.supM_id OR :supervisor_id2 = sm_type.supM_id)
            LIMIT 1
            ";
            
            $validateStmt = $conn->prepare($validateStudentQuery);
            $validateStmt->bindValue(':student_id', $adj_student_id);
            $validateStmt->bindValue(':supervisor_id1', $adj_supervisor_id);
            $validateStmt->bindValue(':supervisor_id2', $adj_supervisor_id);
            $validateStmt->execute();
            $studentAssignment = $validateStmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$studentAssignment) {
                return json_encode([
                    "status" => "error", 
                    "error" => "Student ID '$adj_student_id' is not assigned to this supervisor"
                ]);
            }

            // Get active session ID
            $sessionStmt = $conn->query("SELECT session_id FROM tbl_academic_session WHERE session_status = 1 LIMIT 1");
            $session = $sessionStmt->fetch(PDO::FETCH_ASSOC);
            $adj_session_id = $session ? $session['session_id'] : null;

            $sql = "
            INSERT INTO tbl_adjustment 
            (adj_student_id, adj_supervisor_id, adj_reason, adj_hours, adj_session_id, adj_date)
            VALUES 
            (:adj_student_id, :adj_supervisor_id, :adj_reason, :adj_hours, :adj_session_id, :adj_date)
            ";

            $stmt = $conn->prepare($sql);
            $stmt->bindParam(':adj_student_id', $adj_student_id);
            $stmt->bindParam(':adj_supervisor_id', $adj_supervisor_id, PDO::PARAM_INT);
            $stmt->bindParam(':adj_reason', $adj_reason);
            $stmt->bindParam(':adj_hours', $adj_hours);
            $stmt->bindParam(':adj_session_id', $adj_session_id);
            $stmt->bindParam(':adj_date', $adj_date);

            if ($stmt->execute()) {
                ob_clean();
                return json_encode(["status" => "success"]);
            } else {
                ob_clean();
                return json_encode(["status" => "error", "error" => "Database insertion failed"]);
            }
        } catch (Exception $e) {
            ob_clean();
            return json_encode(["status" => "error", "error" => "System error: " . $e->getMessage()]);
        } finally {
            ob_end_clean();
        }
    }


    function getSupervisorAssignedSubjects($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        $sql = "SELECT sub_code, sub_section, c.session_name, b.supM_id
                FROM tbl_subjects AS a
                INNER JOIN tbl_supervisors_master AS b ON b.supM_id = a.sub_supM_id
                INNER JOIN tbl_academic_session AS c ON c.session_id = a.sub_academic_session_id
                WHERE b.supM_id = :supM_id";
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":supM_id", $json["supM_id"], PDO::PARAM_STR);
        $stmt->execute();
        return json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    function getScholarsAssignedDutyForQrScanning($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        $sql = "SELECT d.assign_stud_id, a.sub_code, a.sub_section, b.session_name
                FROM tbl_subjects AS a
                INNER JOIN tbl_academic_session AS b ON b.session_id = a.sub_academic_session_id
                INNER JOIN tbl_office_master AS c ON c.off_subject_id = a.sub_id
                INNER JOIN tbl_assign_scholars AS d ON d.assign_office_id = c.off_id
                INNER JOIN tbl_activescholars AS e ON e.stud_active_id = d.assign_stud_id
                INNER JOIN tbl_scholars AS f ON f.stud_id = e.stud_active_id
                WHERE d.assign_stud_id = :assign_stud_id";
        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":assign_stud_id", $json["assign_stud_id"], PDO::PARAM_STR);
        $stmt->execute();
        return json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    function updateSubjectSupervisor($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        $sql = "UPDATE tbl_subjects 
            SET sub_supM_id = :supM_id 
            WHERE sub_code = :sub_code 
              AND sub_section = :sub_section 
              AND sub_academic_session_id = (
                SELECT session_id FROM tbl_academic_session WHERE session_name = :session_name
              )";

        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":supM_id", $json["supM_id"]);
        $stmt->bindParam(":sub_code", $json["sub_code"]);
        $stmt->bindParam(":sub_section", $json["sub_section"]);
        $stmt->bindParam(":session_name", $json["session_name"]);

        if ($stmt->execute()) {
            return json_encode(["success" => true]);
        } else {
            return json_encode(["success" => false, "error" => $stmt->errorInfo()]);
        }
    }

    // MARKETING SIDE

    function getReferrals($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        $sql = "SELECT 
                a.freshmen_ref_id,
                a.freshmen_ref_firstname,
                a.freshmen_ref_middle_name,
                a.freshmen_ref_lastname,
                a.freshmen_ref_contact_number,
                a.freshmen_ref_email_add,
                a.freshmen_ref_address,
                a.freshmen_ref_shs_school,
                a.freshmen_ref_academic_session_id,
                a.freshmen_ref_scholar_id,
                a.freshmen_ref_status,  -- include status
                c.stud_name AS referred_by_scholar
            FROM tbl_freshmen_refferal AS a
            LEFT JOIN tbl_activescholars AS b ON b.stud_active_id = a.freshmen_ref_scholar_id
            LEFT JOIN tbl_scholars AS c ON c.stud_id = b.stud_active_id
            ORDER BY a.freshmen_ref_id";

        $stmt = $conn->prepare($sql);
        $stmt->execute();

        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return json_encode(["success" => true, "data" => $results]);
    }

    function getReferralCounts($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        try {
            // Count all referrals
            $sqlTotal = "SELECT COUNT(*) as total FROM tbl_freshmen_refferal";
            $sqlAccepted = "SELECT COUNT(*) as accepted FROM tbl_freshmen_refferal WHERE freshmen_ref_status = 1";
            $sqlDeclined = "SELECT COUNT(*) as declined FROM tbl_freshmen_refferal WHERE freshmen_ref_status = 2";

            $total = $conn->query($sqlTotal)->fetch(PDO::FETCH_ASSOC)["total"];
            $accepted = $conn->query($sqlAccepted)->fetch(PDO::FETCH_ASSOC)["accepted"];
            $declined = $conn->query($sqlDeclined)->fetch(PDO::FETCH_ASSOC)["declined"];

            return json_encode([
                "success" => true,
                "data" => [
                    "total" => $total,
                    "accepted" => $accepted,
                    "declined" => $declined
                ]
            ]);
        } catch (PDOException $e) {
            return json_encode([
                "success" => false,
                "message" => "Database error: " . $e->getMessage()
            ]);
        }
    }


    function updateReferralStatus($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        $referralId = $json['freshmen_ref_id'];
        $newStatus = $json['freshmen_ref_status']; // 1 = Accept, 2 = Decline

        // Validate status
        if (!in_array($newStatus, [1, 2])) {
            return json_encode(["success" => false, "error" => "Invalid status value."]);
        }

        $sql = "UPDATE tbl_freshmen_refferal 
            SET freshmen_ref_status = :status 
            WHERE freshmen_ref_id = :id";

        $stmt = $conn->prepare($sql);
        $stmt->bindParam(':status', $newStatus);
        $stmt->bindParam(':id', $referralId);

        if ($stmt->execute()) {
            return json_encode(["success" => true]);
        } else {
            return json_encode(["success" => false, "error" => "Update failed"]);
        }
    }

    function updateMarketingProfile($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        // Hash the password before saving
        $hashedPassword = password_hash($json["adm_password"], PASSWORD_BCRYPT);

        $sql = "UPDATE tbl_marketing 
            SET adm_name = :adm_name, 
                adm_email = :adm_email, 
                adm_password = :adm_password,
                adm_image_filename = :adm_image_filename,
                adm_user_level = :adm_user_level,
                adm_authentication_status = :adm_authentication_status
            WHERE adm_id = :adm_id";

        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":adm_name", $json["adm_name"]);
        $stmt->bindParam(":adm_email", $json["adm_email"]);
        $stmt->bindParam(":adm_password", $hashedPassword); // hashed password
        $stmt->bindParam(":adm_image_filename", $json["adm_image_filename"]);
        $stmt->bindParam(":adm_user_level", $json["adm_user_level"]);
        $stmt->bindParam(":adm_authentication_status", $json["adm_authentication_status"]);
        $stmt->bindParam(":adm_id", $json["adm_id"]);

        if ($stmt->execute()) {
            return 1; // Successfully updated
        } else {
            return 0; // Failed to update
        }
    }
    function getMarketingProfile($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        try {
            if (isset($json["admin_id"]) && !empty($json["admin_id"])) {
                // 🔹 Search by ID
                $sql = "SELECT * FROM tbl_admin WHERE adm_id = :admin_id";
                $stmt = $conn->prepare($sql);
                $stmt->bindParam(":admin_id", $json["admin_id"], PDO::PARAM_INT);
            } elseif (isset($json["admin_email"]) && !empty($json["admin_email"])) {
                // 🔹 Search by Email
                $sql = "SELECT * FROM tbl_admin WHERE adm_email = :admin_email";
                $stmt = $conn->prepare($sql);
                $stmt->bindParam(":admin_email", $json["admin_email"], PDO::PARAM_STR);
            } else {
                return json_encode([
                    "success" => false,
                    "message" => "Either admin_id or admin_email is required"
                ]);
            }

            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($result) {
                return json_encode([
                    "success" => true,
                    "data" => $result
                ]);
            } else {
                return json_encode([
                    "success" => false,
                    "message" => "Admin profile not found"
                ]);
            }
        } catch (PDOException $e) {
            return json_encode([
                "success" => false,
                "message" => "Database error: " . $e->getMessage()
            ]);
        }
    }

    function updateMarketing2FA($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        
        try {
            $sql = "UPDATE tbl_admin SET adm_authentication_status = :authentication_status WHERE adm_email = :admin_email";
            $stmt = $conn->prepare($sql);
            $stmt->bindParam(":authentication_status", $json["authentication_status"], PDO::PARAM_INT);
            $stmt->bindParam(":admin_email", $json["admin_email"], PDO::PARAM_STR);
            
            if ($stmt->execute()) {
                return 1; // Successfully updated
            } else {
                return 0; // Failed to update
            }
        } catch (PDOException $e) {
            return 0; // Database error
        }
    }

    function updateMarketingPassword($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        
        try {
            // Hash the new password
            $hashedPassword = password_hash($json["new_password"], PASSWORD_DEFAULT);
            
            $sql = "UPDATE tbl_admin SET adm_password = :new_password WHERE adm_email = :admin_email";
            $stmt = $conn->prepare($sql);
            $stmt->bindParam(":new_password", $hashedPassword);
            $stmt->bindParam(":admin_email", $json["admin_email"], PDO::PARAM_STR);
            
            if ($stmt->execute()) {
                return 1; // Successfully updated
            } else {
                return 0; // Failed to update
            }
        } catch (PDOException $e) {
            return 0; // Database error
        }
    }

    function uploadJobType($json)
    {
        include "connection.php"; // uses $conn

        if (!isset($_POST['json'])) {
            echo json_encode(["success" => false, "message" => "Missing job data"]);
            return;
        }

        $jsonData = json_decode($_POST['json'], true);

        $job_name = $jsonData['job_name'] ?? '';
        $job_stud_id = $jsonData['job_stud_id'] ?? null;

        // 1️⃣ Get active academic session
        $sessionStmt = $conn->prepare("SELECT session_id FROM tbl_academic_session WHERE session_status = 1 LIMIT 1");
        $sessionStmt->execute();
        $activeSession = $sessionStmt->fetch(PDO::FETCH_ASSOC);

        if (!$activeSession) {
            echo json_encode(["success" => false, "message" => "No active academic session found"]);
            return;
        }
        $job_academic_session_id = $activeSession['session_id'];

        // 2️⃣ Check if file is uploaded
        if (!isset($_FILES['job_image_file'])) {
            echo json_encode(["success" => false, "message" => "No file uploaded"]);
            return;
        }

        $file = $_FILES['job_image_file'];
        $uploadDir = __DIR__ . "/uploads/job_images/";

        // Create folder if not exists
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        // 3️⃣ Extract job name (first part of job_name) and sanitize for filename
        $fileBaseName = preg_replace('/[^a-zA-Z0-9]/', '_', strtok($job_name, ' ')); // Take the first word, sanitize it

        // 4️⃣ Check for existing files with the same base name
        $existingFiles = glob($uploadDir . $fileBaseName . "_*.{jpg,png,gif,jpeg}", GLOB_BRACE);
        $nextIndex = count($existingFiles) + 1; // The next available number for the new file

        // Ensure file extension remains the same
        $fileExtension = pathinfo($file["name"], PATHINFO_EXTENSION);
        $fileName = $fileBaseName . "_" . $nextIndex . "." . $fileExtension;  // Increment the filename with the index
        $targetFile = $uploadDir . $fileName;

        // 5️⃣ Move uploaded file
        if (move_uploaded_file($file["tmp_name"], $targetFile)) {
            try {
                // 6️⃣ Insert into tbl_job_type
                $sql = "INSERT INTO tbl_job_type (job_name, job_academic_session_id, job_image_file, job_stud_id) 
                    VALUES (:job_name, :job_academic_session_id, :job_image_file, :job_stud_id)";
                $stmt = $conn->prepare($sql);
                $stmt->execute([
                    ':job_name' => $job_name,
                    ':job_academic_session_id' => $job_academic_session_id,
                    ':job_image_file' => $fileName,  // Store the same name in database
                    ':job_stud_id' => $job_stud_id,
                ]);

                echo json_encode([
                    "success" => true,
                    "message" => "Job type uploaded successfully",
                    "file" => $fileName,
                    "file_url" => "http://localhost/finalhk/api/uploads/job_images/" . $fileName
                ]);
            } catch (PDOException $e) {
                echo json_encode([
                    "success" => false,
                    "message" => "Database error: " . $e->getMessage()
                ]);
            }
        } else {
            echo json_encode(["success" => false, "message" => "Failed to move uploaded file"]);
        }
    }
    function getJobType($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        $sql = "SELECT * FROM tbl_job_type WHERE job_stud_id = :job_stud_id";

        $stmt = $conn->prepare($sql);
        $stmt->bindParam(":job_stud_id", $json["job_stud_id"], PDO::PARAM_INT);
        $stmt->execute();

        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        return json_encode($result);
    }
    function getAnnouncement($json)
    {
        include "connection.php";
        $json = json_decode($json, true);

        try {
            $sql = "SELECT 
                    a.announcement_id,
                    a.announcement_name,
                    a.announcement_details,
                    a.announcement_date_created,
                    a.announcement_date_modified,
                    ad.adm_name,
                    -- ul.userLevel_name,
                    s.session_name
                    
                FROM tbl_announcements a
                INNER JOIN tbl_admin ad 
                    ON a.announcement_admin_id = ad.adm_id
                -- INNER JOIN tbl_userlevel ul 
                --     ON a.announcement_user_level_id = ul.userLevel_id
                INNER JOIN tbl_academic_session s 
                    ON a.announcement_academic_session_id = s.session_id
                ORDER BY a.announcement_date_created DESC";

            $stmt = $conn->prepare($sql);
            $stmt->execute();
            $announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if ($announcements) {
                return json_encode($announcements);
            } else {
                return json_encode([]);
            }
        } catch (PDOException $e) {
            return json_encode([
                "status" => "error",
                "message" => $e->getMessage()
            ]);
        }
    }

    // OCR WORKFLOW METHODS

    function checkOcrEligibility($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        
        try {
            $sql = "SELECT COUNT(*) as count FROM tbl_ocr WHERE ocr_studActive_id = :stud_active_id";
            $stmt = $conn->prepare($sql);
            $stmt->bindParam(":stud_active_id", $json["stud_active_id"]);
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            $hasExistingOcr = intval($result['count']) > 0;
            
            return json_encode([
                "success" => true,
                "has_existing_ocr" => $hasExistingOcr,
                "requires_approval" => $hasExistingOcr
            ]);
        } catch (PDOException $e) {
            return json_encode([
                "success" => false,
                "error" => $e->getMessage()
            ]);
        }
    }

    function createOcrRequest($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        
        try {
            $conn->beginTransaction();
            
            $sql = "INSERT INTO tbl_ocr_request (ocr_request_studActive_id, ocr_request_status, ocr_request_reason, ocr_request_date) 
                    VALUES (:stud_active_id, 'Pending', :reason, NOW())";
            $stmt = $conn->prepare($sql);
            $stmt->bindParam(":stud_active_id", $json["stud_active_id"]);
            $stmt->bindParam(":reason", $json["reason"]);
            
            if ($stmt->execute()) {
                $conn->commit();
                return json_encode([
                    "success" => true,
                    "message" => "OCR request submitted successfully. Please wait for admin approval."
                ]);
            } else {
                $conn->rollBack();
                return json_encode([
                    "success" => false,
                    "error" => "Failed to create OCR request"
                ]);
            }
        } catch (PDOException $e) {
            $conn->rollBack();
            return json_encode([
                "success" => false,
                "error" => $e->getMessage()
            ]);
        }
    }

    function getOcrRequestStatus($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        
        try {
            $sql = "SELECT ocr_request_id, ocr_request_status, ocr_request_reason, ocr_request_date 
                    FROM tbl_ocr_request 
                    WHERE ocr_request_studActive_id = :stud_active_id 
                    ORDER BY ocr_request_date DESC 
                    LIMIT 1";
            $stmt = $conn->prepare($sql);
            $stmt->bindParam(":stud_active_id", $json["stud_active_id"]);
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($result) {
                return json_encode([
                    "success" => true,
                    "request" => $result
                ]);
            } else {
                return json_encode([
                    "success" => true,
                    "request" => null
                ]);
            }
        } catch (PDOException $e) {
            return json_encode([
                "success" => false,
                "error" => $e->getMessage()
            ]);
        }
    }

    function getPendingOcrRequests($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        
        try {
            $sql = "SELECT 
                        a.ocr_request_id,
                        a.ocr_request_studActive_id,
                        a.ocr_request_status,
                        a.ocr_request_reason,
                        a.ocr_request_date,
                        b.stud_name,
                        c.program_and_year
                    FROM tbl_ocr_request a
                    LEFT JOIN tbl_scholars b ON b.stud_id = a.ocr_request_studActive_id
                    LEFT JOIN tbl_activescholars c ON c.stud_active_id = a.ocr_request_studActive_id
                    WHERE a.ocr_request_status = 'Pending'
                    ORDER BY a.ocr_request_date DESC";
            $stmt = $conn->prepare($sql);
            $stmt->execute();
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            return json_encode([
                "success" => true,
                "requests" => $results
            ]);
        } catch (PDOException $e) {
            return json_encode([
                "success" => false,
                "error" => $e->getMessage()
            ]);
        }
    }

    function approveOcrRequest($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        
        try {
            $conn->beginTransaction();
            
            $sql = "UPDATE tbl_ocr_request 
                    SET ocr_request_status = 'Approved' 
                    WHERE ocr_request_id = :request_id";
            $stmt = $conn->prepare($sql);
            $stmt->bindParam(":request_id", $json["request_id"]);
            
            if ($stmt->execute()) {
                $conn->commit();
                return json_encode([
                    "success" => true,
                    "message" => "OCR request approved successfully"
                ]);
            } else {
                $conn->rollBack();
                return json_encode([
                    "success" => false,
                    "error" => "Failed to approve OCR request"
                ]);
            }
        } catch (PDOException $e) {
            $conn->rollBack();
            return json_encode([
                "success" => false,
                "error" => $e->getMessage()
            ]);
        }
    }

    function declineOcrRequest($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        
        try {
            $conn->beginTransaction();
            
            $sql = "UPDATE tbl_ocr_request 
                    SET ocr_request_status = 'Declined' 
                    WHERE ocr_request_id = :request_id";
            $stmt = $conn->prepare($sql);
            $stmt->bindParam(":request_id", $json["request_id"]);
            
            if ($stmt->execute()) {
                $conn->commit();
                return json_encode([
                    "success" => true,
                    "message" => "OCR request declined successfully"
                ]);
            } else {
                $conn->rollBack();
                return json_encode([
                    "success" => false,
                    "error" => "Failed to decline OCR request"
                ]);
            }
        } catch (PDOException $e) {
            $conn->rollBack();
            return json_encode([
                "success" => false,
                "error" => $e->getMessage()
            ]);
        }
    }

    function completeOcrRequest($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        
        try {
            $conn->beginTransaction();
            
            $sql = "UPDATE tbl_ocr_request 
                    SET ocr_request_status = 'Completed' 
                    WHERE ocr_request_id = :request_id";
            $stmt = $conn->prepare($sql);
            $stmt->bindParam(":request_id", $json["request_id"]);
            
            if ($stmt->execute()) {
                $conn->commit();
                return json_encode([
                    "success" => true,
                    "message" => "OCR request marked as completed"
                ]);
            } else {
                $conn->rollBack();
                return json_encode([
                    "success" => false,
                    "error" => "Failed to complete OCR request"
                ]);
            }
        } catch (PDOException $e) {
            $conn->rollBack();
            return json_encode([
                "success" => false,
                "error" => $e->getMessage()
            ]);
        }
    }

    // FRESH STUDENT REFERRAL METHODS

    function getApprovedReferralsCount($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        
        try {
            $sql = "SELECT COUNT(*) as approved_count 
                    FROM tbl_freshmen_refferal 
                    WHERE freshmen_ref_scholar_id = :scholar_id 
                    AND freshmen_ref_status = 1";
            $stmt = $conn->prepare($sql);
            $stmt->bindParam(":scholar_id", $json["stud_active_id"]);
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            return json_encode([
                "success" => true,
                "approved_count" => intval($result['approved_count']),
                "max_leads" => 5
            ]);
        } catch (PDOException $e) {
            return json_encode([
                "success" => false,
                "error" => $e->getMessage()
            ]);
        }
    }

    function getReferralStatusList($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        
        try {
            $sql = "SELECT 
                        freshmen_ref_id,
                        freshmen_ref_firstname,
                        freshmen_ref_middle_name,
                        freshmen_ref_lastname,
                        freshmen_ref_contact_number,
                        freshmen_ref_email_add,
                        freshmen_ref_status
                    FROM tbl_freshmen_refferal 
                    WHERE freshmen_ref_scholar_id = :scholar_id 
                    ORDER BY freshmen_ref_id DESC";
            $stmt = $conn->prepare($sql);
            $stmt->bindParam(":scholar_id", $json["stud_active_id"]);
            $stmt->execute();
            $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            return json_encode([
                "success" => true,
                "referrals" => $results
            ]);
        } catch (PDOException $e) {
            return json_encode([
                "success" => false,
                "error" => $e->getMessage()
            ]);
        }
    }

    function getReferralApprovalDetails($json)
    {
        include "connection.php";
        $json = json_decode($json, true);
        
        try {
            $sql = "SELECT 
                        freshmen_ref_id,
                        freshmen_ref_firstname,
                        freshmen_ref_middle_name,
                        freshmen_ref_lastname,
                        freshmen_ref_contact_number,
                        freshmen_ref_email_add,
                        freshmen_ref_status,
                        freshmen_ref_address,
                        freshmen_ref_shs_school
                    FROM tbl_freshmen_refferal 
                    WHERE freshmen_ref_id = :referral_id";
            $stmt = $conn->prepare($sql);
            $stmt->bindParam(":referral_id", $json["referral_id"]);
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($result) {
                return json_encode([
                    "success" => true,
                    "referral" => $result
                ]);
            } else {
                return json_encode([
                    "success" => false,
                    "error" => "Referral not found"
                ]);
            }
        } catch (PDOException $e) {
            return json_encode([
                "success" => false,
                "error" => $e->getMessage()
            ]);
        }
    }
}

$json = isset($_POST["json"]) ? $_POST["json"] : "0";
$operation = isset($_POST["operation"]) ? $_POST["operation"] : "0";
$transaction = new Transaction();

switch ($operation) {
    case "getStudentsDetailsAndStudentDutyAssign":
        echo $transaction->getStudentsDetailsAndStudentDutyAssign($json);
        break;
    case "getAssignedScholars":
        echo $transaction->getAssignedScholars($json);
        break;
    case "getStudentDtr":
        echo $transaction->getStudentDtr($json);
        break;
    case "studentsAttendance":
        echo $transaction->studentsAttendance($json);
        break;
    case "submitStudentFacilitatorEvaluation":
        echo $transaction->submitStudentFacilitatorEvaluation($json);
        break;
    case "getStudentDutyData":
        echo $transaction->getStudentDutyData();
        break;
    case "getActiveAndAssignedScholars":
        echo $transaction->getActiveAndAssignedScholars();
        break;
    case "getActiveAndRenewedScholars":
        echo $transaction->getActiveAndRenewedScholars();
        break;
    case "getNearlyFinishedandFinishedScholar":
        echo $transaction->getNearlyFinishedandFinishedScholar();
        break;
    case "getAllStudentFacilitator":
        echo $transaction->getAllStudentFacilitator();
        break;
    case "getAllOfficeScholar":
        echo $transaction->getAllOfficeScholar();
        break;
    case "getScholarAllAvailableSchedule":
        echo $transaction->getScholarAllAvailableSchedule($json);
        break;
    case "getAllSubjects":
        echo $transaction->getAllSubjects();
        break;
    case "updateScholarsProfile":
        echo $transaction->updateScholarsProfile($json);
        break;
    case "updatePassword":
        echo $transaction->updatePassword($json);
        break;
    case "getRequestSchedule":
        echo json_encode($transaction->getRequestSchedule($json));
        break;
    case "sendRequestSchedule":
        echo $transaction->sendRequestSchedule($json);
        break;
    case "getRequestedSchedule":
        echo $transaction->getRequestedSchedule();
        break;
    case "updateRequestedScheduleStatusAndAddFacilitator":
        echo $transaction->updateRequestedScheduleStatusAndAddFacilitator($json);
        break;
    case "scholarAssignedChecker":
        echo json_encode($transaction->scholarAssignedChecker($json));
        break;
    case "updateLoginAttempts":
        echo $transaction->updateLoginAttempts($json);
        break;
    case "getStudentProfile":
        echo $transaction->getStudentProfile($json);
        break;
    case "getSupervisorProfile":
        echo $transaction->getSupervisorProfile($json);
        break;
    case "verifyAndUpdatePassword":
        echo $transaction->verifyAndUpdatePassword($json);
        break;
    case "updateTwoFactorAuthenticationStudent":
        echo $transaction->updateTwoFactorAuthenticationStudent($json);
        break;
    case "authenticationChecker":
        echo $transaction->authenticationChecker($json);
        break;
    case "updateAdvisorProfile":
        echo $transaction->updateAdvisorProfile($json);
        break;
    case "updateTwoFactorAuthenticationAdvisor":
        echo $transaction->updateTwoFactorAuthenticationAdvisor($json);
        break;
    case "getSupervisorSubjects":
        echo $transaction->getSupervisorSubjects($json);
        break;
    case "verfityAndUpdateAdvisorPassword":
        echo $transaction->verfityAndUpdateAdvisorPassword($json);
        break;
    case "getStudentRemainingHours":
        echo $transaction->getStudentRemainingHours($json);
        break;
    case "getStudentComplaints":
        echo $transaction->getStudentComplaints($json);
        break;
    case "getTotalReferrals":
        echo $transaction->getTotalReferrals($json);
        break;
    case "getAllReferrals":
        echo $transaction->getAllReferrals($json);
        break;
    case "addFreshmenReferral":
        echo $transaction->addFreshmenReferral($json);
        break;
    case "addScholarSchedule":
        echo $transaction->addScholarSchedule($json);
        break;
    case "submitStudentEvaluationOffice":
        echo $transaction->submitStudentEvaluationOffice($json);
        break;
    case "getEvaluationOfficeQuestions":
        echo $transaction->getEvaluationOfficeQuestions();
        break;
    case "getEvaluationSfQuestions":
        echo $transaction->getEvaluationSfQuestions();
        break;
    case "addScholarHourDeduction":
        echo $transaction->addScholarHourDeduction($json);
        break;
    case "getSupervisorAssignedSubjects":
        echo $transaction->getSupervisorAssignedSubjects($json);
        break;
    case "getScholarsAssignedDutyForQrScanning":
        echo $transaction->getScholarsAssignedDutyForQrScanning($json);
        break;
    case "getReferrals":
        echo $transaction->getReferrals($json);
        break;
    case "getReferralCounts":
        echo $transaction->getReferralCounts($json);
        break;
    case "updateReferralStatus":
        echo $transaction->updateReferralStatus($json);
        break;
    case "updateMarketingProfile":
        echo $transaction->updateMarketingProfile($json);
        break;
    case "getMarketingProfile":
        echo $transaction->getMarketingProfile($json);
        break;
    case "updateMarketing2FA":
        echo $transaction->updateMarketing2FA($json);
        break;
    case "updateMarketingPassword":
        echo $transaction->updateMarketingPassword($json);
        break;
    case "uploadJobType":
        echo $transaction->uploadJobType($json);
        break;
    case "getJobType":
        echo $transaction->getJobType($json);
        break;
    case "getAnnouncement":
        echo $transaction->getAnnouncement($json);
        break;
    case "updateSubjectSupervisor": {
            echo $transaction->updateSubjectSupervisor($json);
        }
        break;
    case "checkOcrEligibility":
        echo $transaction->checkOcrEligibility($json);
        break;
    case "getSFDutyInfo":
        echo $transaction->getSFDutyInfo($json);
        break;
    case "createOcrRequest":
        echo $transaction->createOcrRequest($json);
        break;
    case "getOcrRequestStatus":
        echo $transaction->getOcrRequestStatus($json);
        break;
    case "getPendingOcrRequests":
        echo $transaction->getPendingOcrRequests($json);
        break;
    case "approveOcrRequest":
        echo $transaction->approveOcrRequest($json);
        break;
    case "declineOcrRequest":
        echo $transaction->declineOcrRequest($json);
        break;
    case "completeOcrRequest":
        echo $transaction->completeOcrRequest($json);
        break;
    case "getApprovedReferralsCount":
        echo $transaction->getApprovedReferralsCount($json);
        break;
    case "getReferralStatusList":
        echo $transaction->getReferralStatusList($json);
        break;
    case "getReferralApprovalDetails":
        echo $transaction->getReferralApprovalDetails($json);
        break;
    default:
        echo json_encode(["error" => "Invalid operation"]);
        break;
}
