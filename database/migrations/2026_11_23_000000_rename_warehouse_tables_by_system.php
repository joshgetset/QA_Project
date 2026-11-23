<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'qams_warehouse';

    private const TABLES = [
        'dim_campus' => 'qams_dim_campus',
        'dim_academic_period' => 'ces_dim_academic_period',
        'dim_ces_program' => 'ces_dim_program',
        'dim_ces_student' => 'ces_dim_student',
        'dim_ces_scholarship' => 'ces_dim_scholarship',
        'fact_ces_enrollment' => 'ces_f_enrolment',
        'fact_ces_registration' => 'ces_f_registration',
        'fact_ces_graduation' => 'ces_f_graduation',
        'dim_hrmis_source_campus' => 'hrmis_dim_source_campus',
        'dim_hrmis_employee' => 'hrmis_dim_employee',
        'dim_hrmis_department' => 'hrmis_dim_department',
        'dim_hrmis_position' => 'hrmis_dim_position',
        'dim_hrmis_employment_status' => 'hrmis_dim_employment_status',
        'dim_hrmis_gender' => 'hrmis_dim_gender',
        'dim_hrmis_education' => 'hrmis_dim_education',
        'fact_hrmis_employee_snapshot' => 'hrmis_f_employee_snapshot',
        'dim_gad_campus' => 'gad_dim_campus',
        'dim_gad_department' => 'gad_dim_department',
        'dim_gad_beneficiary' => 'gad_dim_beneficiary',
        'dim_gad_proposal' => 'gad_dim_proposal',
        'dim_gad_employee' => 'gad_dim_employee',
        'fact_gad_proposal' => 'gad_f_proposal',
        'fact_gad_proposal_beneficiary' => 'gad_f_proposal_beneficiary',
        'fact_gad_accomplishment' => 'gad_f_accomplishment',
        'fact_gad_employee_login' => 'gad_f_employee_login',
    ];

    public function up(): void
    {
        $this->renameTables(self::TABLES);
    }

    public function down(): void
    {
        $this->renameTables(array_flip(self::TABLES));
    }

    private function renameTables(array $tables): void
    {
        $warehouse = DB::connection($this->getConnection());

        if ($warehouse->getDriverName() === 'mysql') {
            // MySQL renames the whole set atomically and updates foreign key references.
            $renames = [];
            foreach ($tables as $from => $to) {
                $renames[] = "`{$from}` TO `{$to}`";
            }
            $warehouse->statement('RENAME TABLE '.implode(', ', $renames));

            return;
        }

        $warehouse->transaction(function () use ($warehouse, $tables) {
            $schema = $warehouse->getSchemaBuilder();
            foreach ($tables as $from => $to) {
                $schema->rename($from, $to);
            }
        });
    }
};
