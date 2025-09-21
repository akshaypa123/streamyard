<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Clip extends Model {
    protected $fillable = ['stream_id','title','path'];
    public function stream(){ return $this->belongsTo(Stream::class); }
}
