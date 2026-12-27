<?php

return [
    'effective_permissions' => [
        'description' => 'このユーザーが実際にアクセスできるフォルダー、機能権限、テナントを、付与経路（直接割当／組織経由）とともに表示します。',
        'live_computation_note' => 'この画面は常にライブ計算されており、キャッシュを経由しません。',
        'role_sources_title' => '役割',
        'direct_role_hint' => 'このリソースに直接割り当てられた役割です。',
        'inherited_role_hint' => '所属組織や親階層から継承された役割です。',
        'via_organization' => ':organization 経由',
        'via_ancestor_organization' => ':organization 経由（祖先組織: :ancestor）',
        'folder_permissions_title' => 'フォルダーごとの権限',
        'no_folder_permissions' => 'アクセス可能なフォルダーはありません。',
        'filter_placeholder' => 'フォルダー名で絞り込み',
        'toggle_folder' => 'フォルダーを開閉',
        'filter_no_match' => '一致するフォルダーがありません。',
        'effective_level' => '実効レベル',
        'contributing_roles' => '権限を持つ役割',
        'granting_folder' => '付与元フォルダー: :folder',
        'granting_folders' => '付与元フォルダー: :folders',
        'direct_grant_hint' => 'このフォルダーで直接付与されています（根拠フォルダー）。',
        'functional_permissions_title' => '機能権限',
        'no_functional_permissions' => '機能権限はありません。',
        'direct_to_user' => 'ユーザーに直接付与',
        'accessible_tenants_title' => 'アクセス可能なスペース',
        'no_accessible_tenants' => 'アクセス可能なスペースはありません。',
    ],
];
