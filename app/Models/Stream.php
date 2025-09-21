<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class Stream extends Model {
    protected $fillable = ['title','room','type','video_path','status','scheduled_at'];
    public function clips(){ return $this->hasMany(Clip::class); }
}
