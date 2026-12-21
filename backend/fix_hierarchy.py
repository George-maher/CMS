#!/usr/bin/env python3
import os
os.chdir('D:\\xampp\\htdocs\\CHproject\\backend')

# Fix 1: UserRole.php - isGeneralSecretary()
with open('app/Enums/UserRole.php', 'r') as f:
    content = f.read()

# Replace isGeneralSecretary method
old_gs = '    public function isGeneralSecretary(): bool\n    {\n        return $this === self::Admin || $this === self::AssistantAdmin;\n    }'
new_gs = '    public function isGeneralSecretary(): bool\n    {\n        return $this === self::Admin;\n    }'

if old_gs in content:
    content = content.replace(old_gs, new_gs)
    print('Fixed isGeneralSecretary()')
else:
    print('Pattern not found for isGeneralSecretary')

with open('app/Enums/UserRole.php', 'w') as f:
    f.write(content)

# Fix 2: UserRole.php - defaultScope()
old_scope = '    public function defaultScope(): UserScope\n    {\n        return match ($this) {\n            self::PlatformAdmin,\n            self::Admin,\n            self::AssistantAdmin => UserScope::Church,\n            // Stage leadership never falls back to a class or personal scope.\n            self::StageAdmin,\n            self::StageSecretary => UserScope::Stage,\n            self::Servant => UserScope::ClassScope,\n            self::Member => UserScope::Self,\n        };\n    }'

new_scope = '    public function defaultScope(): UserScope\n    {\n        return match ($this) {\n            self::PlatformAdmin,\n            self::Admin => UserScope::Church,\n            // Assistant Admin operates at stage level, never church-wide.\n            self::AssistantAdmin => UserScope::Stage,\n            // Stage leadership never falls back to a class or personal scope.\n            self::StageAdmin,\n            self::StageSecretary => UserScope::Stage,\n            self::Servant => UserScope::ClassScope,\n            self::Member => UserScope::Self,\n        };\n    }'

if old_scope in content:
    content = content.replace(old_scope, new_scope)
    print('Fixed defaultScope()')
else:
    print('Pattern not found for defaultScope')

with open('app/Enums/UserRole.php', 'w') as f:
    f.write(content)

# Fix 3: Permission.php - defaultRolePermissions()
with open('app/Models/Permission.php', 'r') as f:
    content = f.read()

old_perms = '    public static function defaultRolePermissions(): array\n    {\n        return [\n            // Platform admins operate only on /platform/* endpoints and must\n            // never hold church-level permissions (manage_users, etc.). They\n            // deliberately have NO entry here.\n            UserRole::Admin->value => self::adminPermissionKeys(),\n            UserRole::AssistantAdmin->value => self::adminPermissionKeys(),\n            UserRole::StageAdmin->value => array_values(array_diff('

new_perms = '    public static function defaultRolePermissions(): array\n    {\n        return [\n            // Platform admins operate only on /platform/* endpoints and must\n            // never hold church-level permissions (manage_users, etc.). They\n            // deliberately have NO entry here.\n            UserRole::Admin->value => self::adminPermissionKeys(),\n            // Assistant Admin has Stage Admin-level operational permissions,\n            // limited to their assigned stage. No church-wide management.\n            UserRole::AssistantAdmin->value => array_values(array_diff('\\n'

if old_perms in content:
    content = content.replace(old_perms, new_perms)
    print('Fixed defaultRolePermissions()')
else:
    print('Pattern not found for defaultRolePermissions')

with open('app/Models/Permission.php', 'w') as f:
    f.write(content)

# Fix 4: User.php - isAdmin()
with open('app/Models/User.php', 'r') as f:
    content = f.read()

old_is_admin = '    public function isAdmin(): bool\n    {\n        return $this->role === UserRole::Admin || $this->role === UserRole::AssistantAdmin;\n    }'
new_is_admin = '    public function isAdmin(): bool\n    {\n        return $this->role === UserRole::Admin;\n    }'

if old_is_admin in content:
    content = content.replace(old_is_admin, new_is_admin)
    print('Fixed isAdmin()')
else:
    print('Pattern not found for isAdmin')

# Fix 5: User.php - isStageAdmin()
old_stage_admin = '    public function isStageAdmin(): bool\n    {\n        return $this->role === UserRole::StageAdmin || $this->role === UserRole::StageSecretary;\n    }'
new_stage_admin = '    public function isStageAdmin(): bool\n    {\n        return $this->role === UserRole::StageAdmin || $this->role === UserRole::StageSecretary || $this->role === UserRole::AssistantAdmin;\n    }'

if old_stage_admin in content:
    content = content.replace(old_stage_admin, new_stage_admin)
    print('Fixed isStageAdmin()')
else:
    print('Pattern not found for isStageAdmin')

with open('app/Models/User.php', 'w') as f:
    f.write(content)

print('\\nAll fixes applied!')