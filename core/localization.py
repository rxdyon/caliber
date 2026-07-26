import json
import logging
from typing import Dict, Optional
from config import Config
from core.storage import DataStorage

class LocalizationService:
    def __init__(self, storage: DataStorage):
        self.storage = storage
        self._messages_cache: Dict[str, Dict] = {}
        self._load_all_languages()
    
    def _load_all_languages(self):
        # подгружаем /locales
        import os
        locales_dir = "locales"
        if not os.path.exists(locales_dir):
            logging.warning(f"Locales directory {locales_dir} not found, using default messages.json")
            # Fallback на старый messages.json
            self._messages_cache = self.storage.load(Config.MESSAGES_FILE, {})
            return
        
        for file in os.listdir(locales_dir):
            if file.endswith('.json'):
                lang_code = file[:-5]  # ru.json -> ru
                try:
                    with open(os.path.join(locales_dir, file), 'r', encoding='utf-8') as f:
                        self._messages_cache[lang_code] = json.load(f)
                    logging.info(f"Loaded language: {lang_code}")
                except Exception as e:
                    logging.error(f"Failed to load locale {file}: {e}")
        
        # Если ничего не загружено, используем messages.json как fallback
        if not self._messages_cache:
            self._messages_cache = self.storage.load(Config.MESSAGES_FILE, {})
            if not self._messages_cache:
                self._messages_cache = {'ru': {}, 'en': {}}

    def get_lang(self, user_id: int) -> str:
        # получаем язык пользователя из базы
        return self.storage.get_user_lang(user_id)

    def set_lang(self, user_id: int, lang: str) -> bool:
        # сохраняем язык пользователя в базу
        if lang in self._messages_cache:
            return self.storage.set_user_lang(user_id, lang)
        return False

    def toggle_lang(self, user_id: int) -> str:
        # переключаем язык пользователя
        current = self.get_lang(user_id)
        available = list(self._messages_cache.keys())
        if not available:
            return 'ru'
        if current in available:
            idx = (available.index(current) + 1) % len(available)
            new_lang = available[idx]
        else:
            new_lang = available[0]
        self.set_lang(user_id, new_lang)
        return new_lang

    def get_text(self, user_id: int, key: str, **kwargs) -> str:
        # локализованный текст 
        lang = self.get_lang(user_id)
        msg_dict = self._messages_cache.get(lang, self._messages_cache.get('ru', {}))
        text = msg_dict.get(key, key)
        if kwargs:
            try:
                text = text.format(**kwargs)
            except KeyError:
                pass
        return text

    def get_localized(self, user_id: int, ru_text: str, en_text: str, **kwargs) -> str:
        # выбор языков (совместимость)
        lang = self.get_lang(user_id)
        if lang == 'ru':
            text = ru_text
        else:
            text = en_text
        if kwargs:
            try:
                text = text.format(**kwargs)
            except KeyError:
                pass
        return text