<?php
/**
 * เงื่อนไข SQL สำหรับหา log และ digest ของโปรเจ็คหนึ่งแบบตรงชื่อ
 *
 * เดิมใช้ LIKE '%ชื่อ%' กับทั้ง request และ response ชื่อสั้นอย่าง form, ai, pos จึงได้ของทุกโปรเจ็ค
 * และ booking ได้ของ carbooking มาด้วย
 */

declare (strict_types = 1);

/**
 * แถวใน mcp_request_log ที่ request ระบุโปรเจ็คนี้ หรือทำงานกับไฟล์ใต้โฟลเดอร์ชื่อนี้
 *
 * @param string $project
 *
 * @return array{0: string, 1: string[]}
 */
function projectLogCondition(string $project): array
{
    // request_params เก็บด้วย json_encode จึงไม่มีช่องว่างรอบ :
    $name = addcslashes(substr((string) json_encode($project, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1), '%_\\');
    $bind = [];
    foreach (['project', 'project_name', 'scope_name', 'database', 'schema'] as $field) {
        $bind[] = '%"'.addcslashes($field, '_').'":"'.$name.'"%';
    }
    $bind[] = '%/'.$name.'/%';
    $bind[] = '%/'.$name.'"%';

    return ['('.implode(' OR ', array_fill(0, count($bind), 'request_params LIKE ?')).')', $bind];
}

/**
 * แถวใน session_digests ของโปรเจ็คนี้ (project_names คั่นด้วย ", ")
 *
 * @param string $project
 *
 * @return array{0: string, 1: string[]}
 */
function projectDigestCondition(string $project): array
{
    return [
        "(primary_project = ? OR CONCAT(', ', project_names, ', ') LIKE ?)",
        [$project, '%, '.addcslashes($project, '%_\\').', %']
    ];
}
