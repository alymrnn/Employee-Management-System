<?php
session_name('emp_mgt');
session_start();

header('Content-Type: application/json; charset=utf-8');
include '../../conn.php';

function leave_records_response($success, $data = [], $message = '', $counts = [])
{
	echo json_encode([
		'success' => $success,
		'message' => $message,
		'data' => $data,
		'counts' => $counts
	], JSON_INVALID_UTF8_SUBSTITUTE);
	exit;
}

/*
 * Cancel an already-approved leave application.
 * The leave is marked leave_status = 'Cancelled' (so dashboards, balances and
 * every other reader of leave_status stop treating it as approved) and who /
 * when / why is stored in the cancel_* audit columns.
 */
function cancel_leave(PDO $conn)
{
	// TODO: add your HR role / session check here if this endpoint can be reached by non-HR users.
	// The employee number below is typed in by the person cancelling. It is recorded for the audit
	// trail; it is not a password or login check.
	$actorEmpNo = trim((string)($_POST['cancel_emp_no'] ?? ''));

	if ($actorEmpNo === '') {
		http_response_code(400);
		leave_records_response(false, [], 'Please enter your employee number.');
	}

	$leaveId = trim((string)($_POST['leave_id'] ?? ''));
	$reason  = trim((string)($_POST['reason'] ?? ''));

	if ($leaveId === '') {
		http_response_code(400);
		leave_records_response(false, [], 'Missing leave application ID.');
	}
	if ($reason === '') {
		http_response_code(400);
		leave_records_response(false, [], 'A cancellation reason is required.');
	}
	if (mb_strlen($reason) > 500) $reason = mb_substr($reason, 0, 500);

	// Get the canceller's name from the employee masterlist.
	$empStmt = $conn->prepare("
		SELECT TOP (1) emp_no, full_name, dept, section, resigned
		FROM [emp_mgt_db].[dbo].[m_employees]
		WHERE LTRIM(RTRIM(emp_no)) = :emp_no
	");
	$empStmt->bindValue(':emp_no', $actorEmpNo, PDO::PARAM_STR);
	$empStmt->execute();
	$actor = $empStmt->fetch(PDO::FETCH_ASSOC);

	if (!$actor) {
		http_response_code(404);
		leave_records_response(false, [], 'Employee number not found in the masterlist.');
	}

	// Only active employees of dept HRMD / section HR are allowed to cancel a leave.
	$isAuthorized =
		strtoupper(trim((string)($actor['dept'] ?? ''))) === 'HRMD' &&
		strtoupper(trim((string)($actor['section'] ?? ''))) === 'HR' &&
		trim((string)($actor['resigned'] ?? '')) === '0';

	if (!$isAuthorized) {
		http_response_code(403);
		leave_records_response(false, [], 'This employee number is not authorized to cancel leave applications. Only active HR employees can cancel.');
	}

	$actorEmpNo = trim((string)$actor['emp_no']);
	$actorName  = trim((string)($actor['full_name'] ?? ''));

	// Only an approved, not-yet-cancelled application can be cancelled.
	$sql = "
		UPDATE f
		SET
			f.leave_status = 'Cancelled',
			f.cancel_reason = :reason,
			f.cancelled_by_emp_no = :actor_emp_no,
			f.cancelled_by_name = :actor_name,
			f.cancelled_date = GETDATE()
		FROM [emp_mgt_db].[dbo].[falpwebv3_leave_form] f
		OUTER APPLY (
			SELECT TOP (1) a.approved_by_status
			FROM [emp_mgt_db].[dbo].[falpwebv3_leave_approval_status] a
			WHERE a.leave_id = f.leave_id
			ORDER BY a.date_updated DESC, a.date_created DESC, a.id DESC
		) s
		WHERE f.leave_id = :leave_id
			AND LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) NOT IN ('cancelled', 'rejected', 'disapproved', 'not fit to work', 'not fit')
			AND (
				LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) = 'approved'
				OR LOWER(LTRIM(RTRIM(ISNULL(s.approved_by_status, '')))) = 'approved'
			)
	";

	$stmt = $conn->prepare($sql);
	$stmt->bindValue(':reason', $reason, PDO::PARAM_STR);
	$stmt->bindValue(':actor_emp_no', $actorEmpNo, PDO::PARAM_STR);
	$stmt->bindValue(':actor_name', $actorName, PDO::PARAM_STR);
	$stmt->bindValue(':leave_id', $leaveId, PDO::PARAM_STR);
	$stmt->execute();

	if ($stmt->rowCount() < 1) {
		http_response_code(409);
		leave_records_response(false, [], 'This leave application is no longer approved or was already cancelled. Refresh the list and try again.');
	}

	leave_records_response(true, [], 'The leave application has been cancelled.');
}

$method = $_POST['method'] ?? '';
if (!in_array($method, ['get_leave_records', 'cancel_leave'], true)) {
	http_response_code(400);
	leave_records_response(false, [], 'Invalid request method.');
}

try {
	if (!isset($conn) || !($conn instanceof PDO)) {
		throw new RuntimeException('The database connection is not available or is not a PDO connection.');
	}

	if ($method === 'cancel_leave') {
		cancel_leave($conn);
	}

	$category = strtoupper(trim($_POST['category'] ?? 'PENDING'));
	if (!in_array($category, ['PENDING', 'HISTORY', 'EMPLOYEE_SUMMARY'], true)) $category = 'PENDING';

	/*
     * One approval-status row is selected per leave_id. If the table contains
     * multiple snapshots, the latest updated/created row is used.
     */
	$sql = "
		WITH LeaveRecords AS (
			SELECT
				f.id,
				f.leave_id,
				f.name,
				f.emp_no,
				e.line_no,
				f.department,
				f.section,
				f.position,
				f.employment_status,
				f.address,
				f.contact_no,
				f.leave_type,
				lt.leave_code,
				f.leave_reason,
				f.leave_illness,
				f.reason_written,
				f.information_received,
				f.information_received_by,
				f.date_from,
				f.date_to,
				f.total_days,
				f.day_unit,
				f.classification,
				f.date_created,
				f.attachment_file_path,
				f.is_checked,
				f.is_reviewed,
				f.is_approved,
				f.is_ftw,
				f.remarks,
				f.leave_status,
				f.file_type,
				f.cancel_reason,
				f.cancelled_by_emp_no,
				f.cancelled_by_name,
				f.cancelled_date,
				s.ftw_by_emp_no,
				s.ftw_by_name,
				s.ftw_by_status,
				s.ftw_by_remarks,
				s.ftw_by_date,
				s.checked_by_emp_no,
				s.checked_by_name,
				s.checked_by_status,
				s.checked_by_remarks,
				s.checked_by_date,
				s.reviewed_by_emp_no,
				s.reviewed_by_name,
				s.reviewed_by_status,
				s.reviewed_by_remarks,
				s.reviewed_by_date,
				s.approved_by_emp_no,
				s.approved_by_name,
				s.approved_by_status,
				s.approved_by_remarks,
				s.approved_by_date,
				CASE
					WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) = 'cancelled' THEN 'Cancelled'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) IN ('not fit to work', 'not fit') THEN 'Not Fit to Work'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) IN ('rejected', 'disapproved') THEN 'Rejected'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(s.ftw_by_status, '')))) IN ('not fit to work', 'not fit') THEN 'Not Fit to Work'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(s.checked_by_status, '')))) IN ('rejected', 'disapproved') THEN 'Rejected'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(s.reviewed_by_status, '')))) IN ('rejected', 'disapproved') THEN 'Rejected'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(s.approved_by_status, '')))) IN ('rejected', 'disapproved') THEN 'Rejected'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) = 'approved'
						OR LOWER(LTRIM(RTRIM(ISNULL(s.approved_by_status, '')))) = 'approved' THEN 'Approved'
					ELSE 'Pending'
				END AS record_category_status,
				CASE
					WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) = 'cancelled' THEN 'Cancelled'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) IN ('not fit to work', 'not fit')
						OR LOWER(LTRIM(RTRIM(ISNULL(s.ftw_by_status, '')))) IN ('not fit to work', 'not fit') THEN 'Not Fit to Work'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) IN ('rejected', 'disapproved')
						OR LOWER(LTRIM(RTRIM(ISNULL(s.checked_by_status, '')))) IN ('rejected', 'disapproved')
						OR LOWER(LTRIM(RTRIM(ISNULL(s.reviewed_by_status, '')))) IN ('rejected', 'disapproved')
						OR LOWER(LTRIM(RTRIM(ISNULL(s.approved_by_status, '')))) IN ('rejected', 'disapproved') THEN 'Rejected'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) = 'approved'
						OR LOWER(LTRIM(RTRIM(ISNULL(s.approved_by_status, '')))) = 'approved' THEN 'Approved'
					WHEN ISNULL(f.is_ftw, 0) = 1
						AND LOWER(LTRIM(RTRIM(ISNULL(s.ftw_by_status, '')))) NOT IN ('fit to work', 'fit') THEN 'Awaiting FTW'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(s.checked_by_status, '')))) <> 'approved' THEN 'Awaiting Checker'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(s.reviewed_by_status, '')))) <> 'approved' THEN 'Awaiting Reviewer'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(s.approved_by_status, '')))) <> 'approved' THEN 'Awaiting Approver'
					ELSE 'Awaiting Approval'
				END AS current_stage,
				CASE
					WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) = 'cancelled' THEN 'Cancelled'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) IN ('not fit to work', 'not fit')
						OR LOWER(LTRIM(RTRIM(ISNULL(s.ftw_by_status, '')))) IN ('not fit to work', 'not fit') THEN 'Not Fit to Work'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) IN ('rejected', 'disapproved')
						OR LOWER(LTRIM(RTRIM(ISNULL(s.checked_by_status, '')))) IN ('rejected', 'disapproved')
						OR LOWER(LTRIM(RTRIM(ISNULL(s.reviewed_by_status, '')))) IN ('rejected', 'disapproved')
						OR LOWER(LTRIM(RTRIM(ISNULL(s.approved_by_status, '')))) IN ('rejected', 'disapproved') THEN 'Rejected'
					WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) = 'approved'
						OR LOWER(LTRIM(RTRIM(ISNULL(s.approved_by_status, '')))) = 'approved' THEN 'Approved'
					ELSE 'Pending'
				END AS display_status
			FROM [emp_mgt_db].[dbo].[falpwebv3_leave_form] f
			OUTER APPLY (
				SELECT TOP (1) a.*
				FROM [emp_mgt_db].[dbo].[falpwebv3_leave_approval_status] a
				WHERE a.leave_id = f.leave_id
				ORDER BY a.date_updated DESC, a.date_created DESC, a.id DESC
			) s
			LEFT JOIN [emp_mgt_db].[dbo].[m_employees] e
				ON e.emp_no = f.emp_no
			LEFT JOIN [emp_mgt_db].[dbo].[m_leave_type] lt
				ON UPPER(LTRIM(RTRIM(lt.leave_type))) =
				UPPER(LTRIM(RTRIM(f.leave_type)))
		)
		SELECT *
		FROM LeaveRecords
		WHERE
			(
				(:category_pending = 'PENDING' AND record_category_status = 'Pending')
				OR
				(:category_history = 'HISTORY' AND record_category_status IN ('Approved', 'Rejected', 'Not Fit to Work', 'Cancelled'))
				OR
				(:category_summary = 'EMPLOYEE_SUMMARY')
			)
		ORDER BY date_created DESC, id DESC
	";

	$stmt = $conn->prepare($sql);
	$stmt->bindValue(':category_pending', $category, PDO::PARAM_STR);
	$stmt->bindValue(':category_history', $category, PDO::PARAM_STR);
	$stmt->bindValue(':category_summary', $category, PDO::PARAM_STR);
	$stmt->execute();
	$records = $stmt->fetchAll(PDO::FETCH_ASSOC);

	$countsSql = "
        WITH StatusRows AS (
            SELECT
                f.leave_id,
                CASE
                    WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) = 'cancelled' THEN 'Cancelled'
                    WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) IN ('not fit to work', 'not fit')
                         OR LOWER(LTRIM(RTRIM(ISNULL(s.ftw_by_status, '')))) IN ('not fit to work', 'not fit') THEN 'Not Fit to Work'
                    WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) IN ('rejected', 'disapproved')
                         OR LOWER(LTRIM(RTRIM(ISNULL(s.checked_by_status, '')))) IN ('rejected', 'disapproved')
                         OR LOWER(LTRIM(RTRIM(ISNULL(s.reviewed_by_status, '')))) IN ('rejected', 'disapproved')
                         OR LOWER(LTRIM(RTRIM(ISNULL(s.approved_by_status, '')))) IN ('rejected', 'disapproved') THEN 'Rejected'
                    WHEN LOWER(LTRIM(RTRIM(ISNULL(f.leave_status, '')))) = 'approved'
                         OR LOWER(LTRIM(RTRIM(ISNULL(s.approved_by_status, '')))) = 'approved' THEN 'Approved'
                    ELSE 'Pending'
                END AS record_status
            FROM [emp_mgt_db].[dbo].[falpwebv3_leave_form] f
            OUTER APPLY (
                SELECT TOP (1) a.*
                FROM [emp_mgt_db].[dbo].[falpwebv3_leave_approval_status] a
                WHERE a.leave_id = f.leave_id
                ORDER BY a.date_updated DESC, a.date_created DESC, a.id DESC
            ) s
        )
        SELECT
            SUM(CASE WHEN record_status = 'Pending' THEN 1 ELSE 0 END) AS pending_count,
            SUM(CASE WHEN record_status IN ('Approved', 'Rejected', 'Not Fit to Work', 'Cancelled') THEN 1 ELSE 0 END) AS history_count
        FROM StatusRows
    ";
	$countStmt = $conn->query($countsSql);
	$countRow = $countStmt ? $countStmt->fetch(PDO::FETCH_ASSOC) : [];

	leave_records_response(true, $records, '', [
		'pending' => (int)($countRow['pending_count'] ?? 0),
		'history' => (int)($countRow['history_count'] ?? 0)
	]);
} catch (Throwable $e) {
	error_log('Leave records error: ' . $e->getMessage());
	http_response_code(500);
	leave_records_response(false, [], 'A server error occurred while loading leave records. Check the server error log for details.');
}
