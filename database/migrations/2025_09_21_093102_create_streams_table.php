<?php
// database/migrations/xxxx_xx_xx_create_streams_table.php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateStreamsTable extends Migration {
    public function up() {
        Schema::create('streams', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->string('room')->unique(); // uuid/slug for the room
            $table->enum('type',['live','prerecorded'])->default('live');
            $table->string('video_path')->nullable(); // for prerecord path
            $table->enum('status',['scheduled','ready','live','ended'])->default('scheduled');
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamps();
        });
    }
    public function down(){ Schema::dropIfExists('streams'); }
}
