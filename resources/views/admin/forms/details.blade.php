<div>
    <label class="ssbc-admin-label" for="title_en">Title English</label>
    <input id="title_en" name="title_en" required class="ssbc-admin-input" value="{{ old('title_en', $editingForm->title_en ?? '') }}">
    @error('title_en') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
</div>
<div>
    <label class="ssbc-admin-label" for="title_ar">Title Arabic</label>
    <input id="title_ar" name="title_ar" required dir="rtl" class="ssbc-admin-input" value="{{ old('title_ar', $editingForm->title_ar ?? '') }}">
    @error('title_ar') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
</div>
<div>
    <label class="ssbc-admin-label" for="description_en">Description English</label>
    <textarea id="description_en" name="description_en" rows="3" class="ssbc-admin-input">{{ old('description_en', $editingForm->description_en ?? '') }}</textarea>
    @error('description_en') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
</div>
<div>
    <label class="ssbc-admin-label" for="description_ar">Description Arabic</label>
    <textarea id="description_ar" name="description_ar" rows="3" dir="rtl" class="ssbc-admin-input">{{ old('description_ar', $editingForm->description_ar ?? '') }}</textarea>
    @error('description_ar') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
</div>
