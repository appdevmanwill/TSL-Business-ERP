<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            $same = implode(' AND ', array_map(fn ($field) => 'NEW."'.$field.'" IS OLD."'.$field.'"', [
                'id', 'event', 'auditable_type', 'auditable_id', 'ip_address', 'user_agent', 'before', 'after', 'metadata', 'created_at', 'updated_at',
            ]));
            DB::unprepared("
                CREATE TRIGGER IF NOT EXISTS audit_events_prevent_update BEFORE UPDATE ON audit_events
                WHEN NOT (
                    {$same}
                    AND (NEW.company_id IS OLD.company_id OR (NEW.company_id IS NULL AND NOT EXISTS (SELECT 1 FROM companies WHERE id = OLD.company_id)))
                    AND (NEW.user_id IS OLD.user_id OR (NEW.user_id IS NULL AND NOT EXISTS (SELECT 1 FROM users WHERE id = OLD.user_id)))
                )
                BEGIN SELECT RAISE(ABORT, 'Audit history is append-only.'); END
            ");
            DB::unprepared("
                CREATE TRIGGER IF NOT EXISTS audit_events_prevent_delete BEFORE DELETE ON audit_events
                BEGIN SELECT RAISE(ABORT, 'Audit history is append-only.'); END
            ");
            // SQLite may suppress an implicit DELETE trigger during INSERT OR REPLACE.
            DB::unprepared("
                CREATE TRIGGER IF NOT EXISTS audit_events_prevent_replace BEFORE INSERT ON audit_events
                WHEN EXISTS (SELECT 1 FROM audit_events WHERE id = NEW.id)
                BEGIN SELECT RAISE(ABORT, 'Audit history is append-only.'); END
            ");
        }
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            foreach (['update' => 'UPDATE', 'delete' => 'DELETE'] as $name => $operation) {
                $trigger = 'audit_events_prevent_'.$name;
                if (! DB::selectOne('SELECT 1 FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name = ?', [$trigger])) {
                    DB::unprepared("CREATE TRIGGER {$trigger} BEFORE {$operation} ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Audit history is append-only.'");
                }
            }
        }

        DB::table('permissions')->insertOrIgnore([
            'slug' => 'audit.view', 'name' => 'View company audit trail', 'module' => 'audit',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $permission = DB::table('permissions')->where('slug', 'audit.view')->value('id');
        DB::table('roles')->where('slug', 'owner')->where('system', true)->orderBy('id')->chunkById(400, function ($roles) use ($permission) {
            DB::table('permission_role')->insertOrIgnore($roles->map(fn ($role) => [
                'role_id' => $role->id, 'permission_id' => $permission,
            ])->all());
        });
    }

    public function down(): void
    {
        // A source rollback retains audit protection, access grants, and history.
    }
};
