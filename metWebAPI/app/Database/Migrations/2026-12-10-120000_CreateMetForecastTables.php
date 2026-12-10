<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Tables for the MET Norway fallback forecast. Kept separate from
 * daily_forecast / hourly_forecast so official forecasts are never overwritten.
 */
class CreateMetForecastTables extends Migration
{
    public function up()
    {
        // One row per location: HTTP caching state required by MET's terms.
        $this->forge->addField([
            'id'            => ['type' => 'INT', 'constraint' => 11, 'auto_increment' => true, 'unsigned' => true],
            'location_id'   => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'latitude'      => ['type' => 'DECIMAL', 'constraint' => '8,4'],
            'longitude'     => ['type' => 'DECIMAL', 'constraint' => '8,4'],
            'last_modified' => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
            'expires_at'    => ['type' => 'DATETIME', 'null' => true],
            'fetched_at'    => ['type' => 'DATETIME', 'null' => true],
            'met_updated_at' => ['type' => 'DATETIME', 'null' => true],
            'last_error'    => ['type' => 'TEXT', 'null' => true],
            'created_at datetime default current_timestamp',
            'updated_at datetime default current_timestamp on update current_timestamp',
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('location_id');
        $this->forge->addForeignKey('location_id', 'locations', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('met_forecast_fetches');

        $this->forge->addField([
            'id'              => ['type' => 'INT', 'constraint' => 11, 'auto_increment' => true, 'unsigned' => true],
            'location_id'     => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'date'            => ['type' => 'DATE'],
            'min_temperature' => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true],
            'max_temperature' => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true],
            'humidity'        => ['type' => 'INT', 'constraint' => 3, 'null' => true],
            'wind_speed'      => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true],
            'weather'         => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
            'symbol_code'     => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
            'created_at datetime default current_timestamp',
            'updated_at datetime default current_timestamp on update current_timestamp',
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['location_id', 'date']);
        $this->forge->addForeignKey('location_id', 'locations', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('met_daily_forecast');

        $this->forge->addField([
            'id'                    => ['type' => 'INT', 'constraint' => 11, 'auto_increment' => true, 'unsigned' => true],
            'met_daily_forecast_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'time'                  => ['type' => 'TIME'],
            'temperature'           => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true],
            'humidity'              => ['type' => 'INT', 'constraint' => 3, 'null' => true],
            'wind_speed'            => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true],
            'precipitation'         => ['type' => 'DECIMAL', 'constraint' => '6,2', 'null' => true],
            'weather'               => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
            'symbol_code'           => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
            'created_at datetime default current_timestamp',
            'updated_at datetime default current_timestamp on update current_timestamp',
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['met_daily_forecast_id', 'time']);
        $this->forge->addForeignKey('met_daily_forecast_id', 'met_daily_forecast', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('met_hourly_forecast');
    }

    public function down()
    {
        $this->forge->dropTable('met_hourly_forecast', true);
        $this->forge->dropTable('met_daily_forecast', true);
        $this->forge->dropTable('met_forecast_fetches', true);
    }
}
