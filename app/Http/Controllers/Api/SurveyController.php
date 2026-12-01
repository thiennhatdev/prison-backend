<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Repositories\SurveyRepository;
use App\Models\Survey;
use Illuminate\Support\Facades\Validator;

class SurveyController extends Controller
{
    public function __construct(
        Request $request, 
        SurveyRepository $surveyRepository,
     )
    {
        $this->request = $request;
        $this->surveyRepository = $surveyRepository;
    }

     public function detail() 
    {
        $detail = $this->surveyRepository->detail($this->request->id, $this->request->user()->id);
    
        return response()->json([
            'success' => true,
            'data' => $detail
        ]);
    }

    public function list(Request $request)
    {
        $posts = $this->surveyRepository->list(
            min(max((int) $request->input('limit', 10), 1), 50),
            $request->user()->id
        );  

        return response()->json([
            'success' => true,
            'data' => $posts,
        ]);
    }

     public function create(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'description' => 'required|string|max:5000',
            'point' => 'required|integer|min:1|max:10',
            'code' => 'nullable|string|max:200',
        ], [
            'description.required' => 'Đánh giá là bắt buộc',
            'point.required' => 'Điểm đánh giá là bắt buộc',
            'point.integer' => 'Điểm đánh giá phải là số'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Dữ liệu không hợp lệ',
                'errors' => $validator->errors(),
            ], 422);
        }

        $survey = Survey::create([
            'title' => $request->user()->name ?? 'Đánh giá',
            'description' => $request->description,
            'code' => $request->code,
            'point' => $request->point,
            'published' => 1,
            'customer_id' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'data' => $survey,
        ]);
    }
}
