<?php
/**
 * Smart LMS — Konfigurasi Database Supabase & Gemini API
 * Salin berkas ini menjadi "config.php" di folder yang sama (public_html/api/config.php).
 * JANGAN pernah menaruh service_role key di frontend (index.html / JavaScript)!
 */
return [
    'app_name'             => 'Smart LMS',
    'timezone'             => 'Asia/Jakarta',

    // Ambil dari Supabase Dashboard -> Settings -> API
    'supabase_url'         => 'https://uiellnzuzunnlrocggoy.supabase.co',
    // Gunakan service_role / secret key (hanya disimpan di server PHP cPanel)
    'supabase_service_key' => 'sb_publishable_d7eM2WOLJpXQIav1aKbiWA_AvKNg6-G',

    // Opsional: Google AI Studio API Key untuk fitur AI Learning Assistant
    'gemini_api_key'       => 'AQ.Ab8RN6KcbCywA48RGUbBjol8iNTaFs9AyUHisEcPEPy-vJlA0A',
    'gemini_model'         => 'gemini-3.5-flash-lite',
];
