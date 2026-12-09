<?php
declare(strict_types=1);

/**
 * api/lib/actions.php — Router 13 action cũ (gas/05-Api.gs) theo đúng bảng
 * đối chiếu docs/04-API-PHP.md mục 5.
 *
 * GĐ2 (PLAN) triển khai `ping`. GĐ3 thêm `login`/`logout`/`requestGradeCode`/
 * `verifyGradeCode` (api/lib/auth.php, api/lib/gradeauth.php). GĐ4 thêm
 * `openAttendance`/`closeAttendance`/`checkin`/`liveRoster`
 * (api/lib/attendance.php, api/lib/roles.php). GĐ5 thêm 4 action ĐỌC cuối
 * cùng — `studentHistory`, `myGrades`, `listClasses`, `listSessions`
 * (api/lib/queries.php) — đủ 13/13 action cũ, không còn nhánh "chưa triển
 * khai" nào trong router này.
 */

const API_VERSION = 'php-0.7';

/** action => 'GET' | 'POST', đúng danh sách 13 action + phương thức cũ. */
const KNOWN_ACTIONS = [
    'ping'             => 'GET',
    'studentHistory'   => 'GET',
    'myGrades'         => 'GET',
    'liveRoster'       => 'GET',
    'listClasses'      => 'GET',
    'listSessions'     => 'GET',
    'login'            => 'POST',
    'logout'           => 'POST',
    'requestGradeCode' => 'POST',
    'verifyGradeCode'  => 'POST',
    'openAttendance'   => 'POST',
    'closeAttendance'  => 'POST',
    'checkin'          => 'POST',

    // GĐ7 — quản trị web tối thiểu (api/lib/admin.php, docs/04-API-PHP.md mục 16).
    // Action MỚI, ngoài 13 action cũ; cùng khuôn phong bì, đều cần token.
    'adminListCourses'   => 'GET',
    'adminListLecturers' => 'GET',
    'adminListClasses'   => 'GET',
    'adminListRoster'    => 'GET',
    'adminListSessions'  => 'GET',
    'adminSaveCourse'    => 'POST',
    'adminSaveClass'     => 'POST',
    'adminSaveSession'   => 'POST',
    'adminSaveStudent'   => 'POST',
    'adminEnroll'        => 'POST',
    'adminUnenroll'      => 'POST',
    'adminImportRoster'  => 'POST',

    // Quản lý tài khoản giảng viên trên web — chỉ ADMIN (api/lib/admin_users.php, docs/04 mục 50).
    'adminListUsers'         => 'GET',
    'adminCreateUser'        => 'POST',
    'adminUpdateUser'        => 'POST',
    'adminResetUserPassword' => 'POST',
    'adminSetUserStatus'     => 'POST',

    // GĐ8 — chuyên cần, nhập điểm CSV, điểm danh tay (api/lib/grading.php, docs/04 mục 17).
    'adminAttendanceReport'     => 'GET',
    'adminGradesReport'         => 'GET',
    'adminSessionAttendance'    => 'GET',
    'adminApplyAttendanceScore' => 'POST',
    'adminImportGrades'         => 'POST',
    'adminSetAttendance'        => 'POST',
    'adminCheckinAudit'         => 'GET',    // đối chiếu giờ điểm danh (docs/04 mục 43)
    // Nhập/xuất điểm theo CLO + nhóm SV (api/lib/clo.php, docs/04 mục 44)
    'cloCourseSetup'          => 'GET',
    'cloClassSetup'           => 'GET',
    'cloScores'               => 'GET',
    'cloReport'               => 'GET',
    'cloSaveClo'              => 'POST',
    'cloSaveSettings'         => 'POST',
    'cloSaveColumn'           => 'POST',
    'cloCopyStructure'        => 'POST',
    'cloSaveGroups'           => 'POST',
    'cloSaveScores'           => 'POST',
    'cloKtExams'              => 'GET',
    'cloKtScores'             => 'GET',
    'cloImportKtClos'         => 'POST',

    // GĐ11 — Phiếu học tập online thực tập KHTĐ (api/lib/khtd.php, docs/04 mục 26).
    'khtdLogin'              => 'POST',
    'khtdListWorksheets'     => 'GET',
    'khtdGetWorksheet'       => 'GET',
    'khtdSaveDraft'          => 'POST',
    'khtdSubmit'             => 'POST',
    'khtdSeedWorksheets'     => 'POST',
    'khtdSetWorksheetStatus' => 'POST',
    'khtdLecturerList'       => 'GET',
    'khtdLecturerSubmission' => 'GET',
    'khtdLecturerGrade'      => 'POST',
    'khtdExportCsv'          => 'GET',
    'khtdRegrade'            => 'POST',
    'khtdAiTest'             => 'GET',
    'khtdActiveCode'         => 'GET',
    'khtdRetake'             => 'POST',
    'khtdSetWorksheetPolicy' => 'POST',
    'khtdGrantRetake'        => 'POST',
    'khtdUploadPhoto'        => 'POST',
    'khtdLogEvent'           => 'POST',   // giám sát chống gian lận (docs/04 mục 39)
    'khtdGsUnlock'           => 'POST',
    'khtdGsBoard'            => 'GET',    // bảng giám sát trực tiếp (thi thực hành Đ&KV)
    'khtdThi'                => 'POST',
    'khtdMoPhongThi'         => 'POST',
    'khtdGuiEmailBai'        => 'POST',   // gửi email kết quả bài đã chốt điểm (mục 39f)   // buổi thi theo ngày giờ hệ thống + mã vào phòng (mục 39e)   // giờ thi: bắt đầu, cộng giờ, thu bài, mở khoá (mục 39c)
    'khtdReviewCode'         => 'POST',   // ôn tập ở nhà (docs/04 mục 40)
    'khtdReviewLogin'        => 'POST',
    'khtdStats'              => 'GET',
    // Mã tham quan Bảo tàng Địa chất 24 giờ (api/lib/gtn.php, docs/04 mục 42)
    'gtnTqStatus'            => 'GET',
    'gtnTqCreate'            => 'POST',
    'gtnTqActivate'          => 'POST',
    'gtnTqStop'              => 'POST',
    // Phiếu luyện thi cuối khóa (api/lib/khtd_exam.php, docs/04 mục 33)
    'khtdStartExam'          => 'POST',
    'khtdSetExamKey'         => 'POST',
    'khtdPracticeBoard'      => 'GET',
    // GĐ12 — lưu trữ cuối học kỳ (api/lib/archive.php, docs/04 mục 32)
    'archivePreview'         => 'GET',
    'archiveList'            => 'GET',
    'archiveReset'           => 'POST',
    // Phòng tương tác trang trình chiếu dkv/ (api/lib/liveroom.php, docs/04 mục 36).
    // roomPoll dùng POST vì mang hostKey (bí mật không đi qua GET/URL).
    'roomOpen'               => 'POST',
    'roomInfo'               => 'GET',
    'roomSubmit'             => 'POST',
    'roomPoll'               => 'POST',
    'roomSetLesson'          => 'POST',
    'roomClose'              => 'POST',
    // OPPM giai đoạn 1 — kỹ năng cơ bản, thỏa thuận, nhật ký (api/lib/oppm.php, docs/04 mục 46).
    'oppmLogin'             => 'POST',
    'oppmMe'                => 'GET',
    'oppmAccept'            => 'POST',
    'oppmResearch'          => 'POST',
    'oppmLog'               => 'POST',
    'oppmMyActivity'        => 'GET',
    'oppmExercises'         => 'GET',
    'oppmExercise'          => 'GET',
    'oppmSaveDraft'         => 'POST',
    'oppmSubmit'            => 'POST',
    'oppmGvMe'              => 'GET',
    'oppmGvAccept'          => 'POST',
    'oppmGvClasses'         => 'GET',
    'oppmGvSaveCohort'      => 'POST',
    'oppmGvJoinCode'        => 'POST',
    'oppmGvBank'            => 'GET',
    'oppmGvAssign'          => 'POST',
    'oppmGvRoster'          => 'GET',
    'oppmGvSubmissions'     => 'GET',
    'oppmGvSubmission'      => 'GET',
    'oppmGvGrade'           => 'POST',
    'oppmGvActivity'        => 'GET',
    'oppmSeed'              => 'POST',
    // OPPM giai đoạn 2 — dự án, phiếu OPPM theo kỳ, biến cố, họp nhóm, tự học (api/lib/oppm_project.php, docs/04 mục 47).
    'oppmProjects'          => 'GET',
    'oppmProject'           => 'GET',
    'oppmSaveSheet'         => 'POST',
    'oppmSubmitSheet'       => 'POST',
    'oppmRespondEvent'      => 'POST',
    'oppmSaveMeeting'       => 'POST',
    'oppmConfirmMeeting'    => 'POST',
    'oppmSaveStudy'         => 'POST',
    'oppmTaskAction'        => 'POST',
    'oppmGvTeams'           => 'GET',
    'oppmGvSaveTeams'       => 'POST',
    'oppmGvScenarios'       => 'GET',
    'oppmGvSaveAssignment'  => 'POST',
    'oppmGvAdvance'         => 'POST',
    'oppmGvProjects'        => 'GET',
    'oppmGvProject'         => 'GET',
    // OPPM giai đoạn 3 — chấm điểm, đánh giá chéo, tổng hợp (docs/04 mục 48)
    'oppmPeerForm'          => 'GET',
    'oppmPeerSubmit'        => 'POST',
    'oppmMyResult'          => 'GET',
    'oppmGvGradeSheet'      => 'POST',
    'oppmGvPeerOpen'        => 'POST',
    'oppmGvSkills'          => 'GET',
    'oppmGvSaveSkills'      => 'POST',
    'oppmGvComputeResults'  => 'POST',
    'oppmGvResults'         => 'GET',
    'oppmGvPublish'         => 'POST',
    'oppmGvExport'          => 'GET',
    // OPPM giai đoạn 4 — khảo sát cuối kỳ, kiểm định thang (docs/04 mục 50)
    'oppmSurvey'            => 'GET',
    'oppmSurveySubmit'      => 'POST',
    'oppmGvSurveyOpen'      => 'POST',
    'oppmGvValidity'        => 'GET',
    'oppmGvExportLong'      => 'GET',
];

/** Điều hướng theo $action, gọi thẳng api_ok()/api_fail() (hai hàm này tự exit). */
function api_dispatch(string $action, string $method, array $params): void
{
    if ($action === '') {
        // Nguyên văn gas/05-Api.gs dòng 73.
        api_fail('Thiếu tham số action.');
        return;
    }

    if (!array_key_exists($action, KNOWN_ACTIONS)) {
        // Nguyên văn gas/05-Api.gs dòng 76 — không đổi để APIService.js không
        // phải sửa (rule 5).
        api_fail('Action không hợp lệ: ' . $action);
        return;
    }

    $expectedMethod = KNOWN_ACTIONS[$action];
    if ($method !== $expectedMethod) {
        api_fail('Action "' . $action . '" phải gọi bằng ' . $expectedMethod . '.');
        return;
    }

    switch ($action) {
        case 'ping':
            action_ping();
            return;

        case 'login':
            action_login($params);
            return;

        case 'logout':
            action_logout($params);
            return;

        case 'requestGradeCode':
            action_request_grade_code($params);
            return;

        case 'verifyGradeCode':
            action_verify_grade_code($params);
            return;

        case 'openAttendance':
            action_open_attendance($params);
            return;

        case 'closeAttendance':
            action_close_attendance($params);
            return;

        case 'checkin':
            action_checkin($params);
            return;

        case 'liveRoster':
            action_live_roster($params);
            return;

        case 'studentHistory':
            action_student_history($params);
            return;

        case 'myGrades':
            action_my_grades($params);
            return;

        case 'listClasses':
            action_list_classes($params);
            return;

        case 'listSessions':
            action_list_sessions($params);
            return;

        case 'adminListCourses':   action_admin_list_courses($params);   return;
        case 'adminListLecturers': action_admin_list_lecturers($params); return;
        case 'adminListClasses':   action_admin_list_classes($params);   return;
        case 'adminListRoster':    action_admin_list_roster($params);    return;
        case 'adminListSessions':  action_admin_list_sessions($params);  return;
        case 'adminSaveCourse':    action_admin_save_course($params);    return;
        case 'adminSaveClass':     action_admin_save_class($params);     return;
        case 'adminSaveSession':   action_admin_save_session($params);   return;
        case 'adminSaveStudent':   action_admin_save_student($params);   return;
        case 'adminEnroll':        action_admin_enroll($params);         return;
        case 'adminUnenroll':      action_admin_unenroll($params);       return;
        case 'adminImportRoster':  action_admin_import_roster($params);  return;

        case 'adminListUsers':         action_admin_list_users($params);          return;
        case 'adminCreateUser':        action_admin_create_user($params);         return;
        case 'adminUpdateUser':        action_admin_update_user($params);         return;
        case 'adminResetUserPassword': action_admin_reset_user_password($params); return;
        case 'adminSetUserStatus':     action_admin_set_user_status($params);     return;

        case 'adminAttendanceReport':     action_admin_attendance_report($params);      return;
        case 'adminGradesReport':         action_admin_grades_report($params);          return;
        case 'adminSessionAttendance':    action_admin_session_attendance($params);     return;
        case 'adminApplyAttendanceScore': action_admin_apply_attendance_score($params); return;
        case 'adminImportGrades':         action_admin_import_grades($params);          return;
        case 'adminSetAttendance':        action_admin_set_attendance($params);         return;
        case 'adminCheckinAudit':         action_admin_checkin_audit($params);          return;
        case 'cloCourseSetup':          action_clo_course_setup($params);       return;
        case 'cloClassSetup':           action_clo_class_setup($params);        return;
        case 'cloScores':               action_clo_scores($params);             return;
        case 'cloReport':               action_clo_report($params);             return;
        case 'cloSaveClo':              action_clo_save_clo($params);           return;
        case 'cloSaveSettings':         action_clo_save_settings($params);      return;
        case 'cloSaveColumn':           action_clo_save_column($params);        return;
        case 'cloCopyStructure':        action_clo_copy_structure($params);     return;
        case 'cloSaveGroups':           action_clo_save_groups($params);        return;
        case 'cloKtExams':              action_clo_kt_exams($params);           return;
        case 'cloKtScores':             action_clo_kt_scores($params);          return;
        case 'cloImportKtClos':         action_clo_import_kt_clos($params);     return;
        case 'cloSaveScores':           action_clo_save_scores($params);        return;

        case 'khtdLogin':              action_khtd_login($params);                return;
        case 'khtdListWorksheets':     action_khtd_list_worksheets($params);      return;
        case 'khtdGetWorksheet':       action_khtd_get_worksheet($params);        return;
        case 'khtdSaveDraft':          action_khtd_save_draft($params);           return;
        case 'khtdSubmit':             action_khtd_submit($params);               return;
        case 'khtdSeedWorksheets':     action_khtd_seed_worksheets($params);      return;
        case 'khtdSetWorksheetStatus': action_khtd_set_worksheet_status($params); return;
        case 'khtdLecturerList':       action_khtd_lecturer_list($params);        return;
        case 'khtdLecturerSubmission': action_khtd_lecturer_submission($params);  return;
        case 'khtdLecturerGrade':      action_khtd_lecturer_grade($params);       return;
        case 'khtdExportCsv':          action_khtd_export_csv($params);           return;
        case 'khtdRegrade':            action_khtd_regrade($params);              return;
        case 'khtdAiTest':             action_khtd_ai_test($params);              return;
        case 'khtdActiveCode':         action_khtd_active_code($params);          return;
        case 'khtdRetake':             action_khtd_retake($params);               return;
        case 'khtdSetWorksheetPolicy': action_khtd_set_worksheet_policy($params); return;
        case 'khtdLogEvent':           action_khtd_log_event($params);            return;
        case 'khtdGsUnlock':           action_khtd_gs_unlock($params);            return;
        case 'khtdGsBoard':            action_khtd_gs_board($params);             return;
        case 'khtdThi':                action_khtd_thi($params);                  return;
        case 'khtdMoPhongThi':         action_khtd_mo_phong_thi($params);         return;
        case 'khtdGuiEmailBai':        action_khtd_gui_email_bai($params);        return;
        case 'khtdReviewCode':         action_khtd_review_code($params);          return;
        case 'khtdReviewLogin':        action_khtd_review_login($params);         return;
        case 'khtdGrantRetake':        action_khtd_grant_retake($params);         return;
        case 'khtdUploadPhoto':        action_khtd_upload_photo($params);         return;
        case 'gtnTqStatus':            action_gtn_tq_status($params);             return;
        case 'gtnTqCreate':            action_gtn_tq_create($params);             return;
        case 'gtnTqActivate':          action_gtn_tq_activate($params);           return;
        case 'gtnTqStop':              action_gtn_tq_stop($params);               return;
        case 'khtdStats':              action_khtd_stats($params);                return;
        case 'khtdStartExam':          action_khtd_start_exam($params);           return;
        case 'khtdSetExamKey':         action_khtd_set_exam_key($params);         return;
        case 'khtdPracticeBoard':      action_khtd_practice_board($params);       return;
        case 'archivePreview':         action_archive_preview($params);           return;
        case 'archiveList':            action_archive_list($params);              return;
        case 'archiveReset':           action_archive_reset($params);             return;
        case 'roomOpen':               action_room_open($params);                 return;
        case 'roomInfo':               action_room_info($params);                 return;
        case 'roomSubmit':             action_room_submit($params);               return;
        case 'roomPoll':               action_room_poll($params);                 return;
        case 'roomSetLesson':          action_room_set_lesson($params);           return;
        case 'roomClose':              action_room_close($params);                return;
        case 'oppmLogin':             action_oppm_login($params);             return;
        case 'oppmMe':                action_oppm_me($params);                return;
        case 'oppmAccept':            action_oppm_accept($params);            return;
        case 'oppmResearch':          action_oppm_research($params);          return;
        case 'oppmLog':               action_oppm_log($params);               return;
        case 'oppmMyActivity':        action_oppm_my_activity($params);       return;
        case 'oppmExercises':         action_oppm_exercises($params);         return;
        case 'oppmExercise':          action_oppm_exercise($params);          return;
        case 'oppmSaveDraft':         action_oppm_save_draft($params);        return;
        case 'oppmSubmit':            action_oppm_submit($params);            return;
        case 'oppmGvMe':              action_oppm_gv_me($params);             return;
        case 'oppmGvAccept':          action_oppm_gv_accept($params);         return;
        case 'oppmGvClasses':         action_oppm_gv_classes($params);        return;
        case 'oppmGvSaveCohort':      action_oppm_gv_save_cohort($params);    return;
        case 'oppmGvJoinCode':        action_oppm_gv_join_code($params);      return;
        case 'oppmGvBank':            action_oppm_gv_bank($params);           return;
        case 'oppmGvAssign':          action_oppm_gv_assign($params);         return;
        case 'oppmGvRoster':          action_oppm_gv_roster($params);         return;
        case 'oppmGvSubmissions':     action_oppm_gv_submissions($params);    return;
        case 'oppmGvSubmission':      action_oppm_gv_submission($params);     return;
        case 'oppmGvGrade':           action_oppm_gv_grade($params);          return;
        case 'oppmGvActivity':        action_oppm_gv_activity($params);       return;
        case 'oppmSeed':              action_oppm_seed($params);              return;
        case 'oppmProjects':          action_oppm_projects($params);          return;
        case 'oppmProject':           action_oppm_project($params);           return;
        case 'oppmSaveSheet':         action_oppm_save_sheet($params);        return;
        case 'oppmSubmitSheet':       action_oppm_submit_sheet($params);      return;
        case 'oppmRespondEvent':      action_oppm_respond_event($params);     return;
        case 'oppmSaveMeeting':       action_oppm_save_meeting($params);      return;
        case 'oppmConfirmMeeting':    action_oppm_confirm_meeting($params);   return;
        case 'oppmSaveStudy':         action_oppm_save_study($params);        return;
        case 'oppmTaskAction':        action_oppm_task_action($params);       return;
        case 'oppmGvTeams':           action_oppm_gv_teams($params);          return;
        case 'oppmGvSaveTeams':       action_oppm_gv_save_teams($params);     return;
        case 'oppmGvScenarios':       action_oppm_gv_scenarios($params);      return;
        case 'oppmGvSaveAssignment':  action_oppm_gv_save_assignment($params);return;
        case 'oppmGvAdvance':         action_oppm_gv_advance($params);        return;
        case 'oppmGvProjects':        action_oppm_gv_projects($params);       return;
        case 'oppmGvProject':         action_oppm_gv_project($params);        return;
        case 'oppmPeerForm':          action_oppm_peer_form($params);         return;
        case 'oppmPeerSubmit':        action_oppm_peer_submit($params);       return;
        case 'oppmMyResult':          action_oppm_my_result($params);         return;
        case 'oppmGvGradeSheet':      action_oppm_gv_grade_sheet($params);    return;
        case 'oppmGvPeerOpen':        action_oppm_gv_peer_open($params);      return;
        case 'oppmGvSkills':          action_oppm_gv_skills($params);         return;
        case 'oppmGvSaveSkills':      action_oppm_gv_save_skills($params);    return;
        case 'oppmGvComputeResults':  action_oppm_gv_compute_results($params); return;
        case 'oppmGvResults':         action_oppm_gv_results($params);        return;
        case 'oppmGvPublish':         action_oppm_gv_publish($params);        return;
        case 'oppmGvExport':          action_oppm_gv_export($params);         return;
        case 'oppmSurvey':            action_oppm_survey($params);            return;
        case 'oppmSurveySubmit':      action_oppm_survey_submit($params);     return;
        case 'oppmGvSurveyOpen':      action_oppm_gv_survey_open($params);    return;
        case 'oppmGvValidity':        action_oppm_gv_validity($params);       return;
        case 'oppmGvExportLong':      action_oppm_gv_export_long($params);    return;
    }
}

/**
 * GET ?action=ping — không đụng CSDL/config bí mật, chỉ xác nhận bản deploy
 * đang chạy đã có code mới (cùng mục đích API_VERSION cũ, gas/05-Api.gs).
 */
function action_ping(): void
{
    api_ok([
        'time'    => date("Y-m-d\TH:i:s"),
        'version' => API_VERSION,
    ]);
}
