-- RBAC: kopiowanie projektów (widoczność pola w „Opis projektu”) — domyślnie dla ról z pełną edycją projektów
INSERT OR IGNORE INTO role_permissions (role_id, permission_key)
SELECT DISTINCT rp.role_id, 'projects.copy'
FROM role_permissions rp
WHERE rp.permission_key = 'projects.edit';
