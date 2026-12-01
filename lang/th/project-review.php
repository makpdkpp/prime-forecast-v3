<?php

return [
    'reasons' => [
        'no_step_history' => 'ไม่มีประวัติสถานะ',
        'estimated' => 'วันที่ประมาณ',
        'step_without_date' => 'ไม่มีวันที่สถานะ',
        'step_before_start' => 'วันที่สถานะก่อนวันเริ่ม',
        'bidding_before_start' => 'วันเสนอราคาก่อนวันเริ่ม',
        'closing_before_start' => 'วันคาดปิดก่อนวันเริ่ม',
        'unmapped_step' => 'ไม่พบสถานะในทะเบียน',
    ],
    'states' => [
        'confirmed' => 'เจ้าของยืนยันแล้ว',
        'resolved' => 'แก้ไขแล้ว',
        'pending' => 'รอข้อมูลจากเจ้าของ',
    ],
    'sources' => [
        'history' => 'ประวัติสถานะ',
        'estimated' => 'ประมาณจากวันเริ่มโครงการ',
        'unknown' => 'ไม่ระบุ',
    ],
];
