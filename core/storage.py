import os
import json
import logging
from config import Config
from typing import Any, Dict, Optional

class DataStorage:
    def __init__(self, base_path: str = "data"):
        self.base_path = base_path
        os.makedirs(base_path, exist_ok=True)
        self._cache: Dict[str, Any] = {}
        self._user_cache: Dict[int, Dict] = {}

    def _get_path(self, filename: str) -> str:
        return os.path.join(self.base_path, filename)

    def load(self, filename: str, default: Any = None) -> Any:
        path = self._get_path(filename)
        if not os.path.exists(path):
            self.save(filename, default or {})
            return default or {}
        try:
            with open(path, 'r', encoding='utf-8') as f:
                data = json.load(f)
            self._cache[filename] = data
            return data
        except (json.JSONDecodeError, ValueError) as e:
            logging.warning(f"Failed to load {filename}: {e}")
            return default or {}

    def save(self, filename: str, data: Any) -> bool:
        path = self._get_path(filename)
        temp_path = path + ".tmp"
        try:
            with open(temp_path, 'w', encoding='utf-8') as f:
                json.dump(data, f, ensure_ascii=False, indent=2)
            os.replace(temp_path, path)
            self._cache[filename] = data
            return True
        except Exception as e:
            logging.error(f"Failed to save {filename}: {e}")
            return False

    def load_text(self, filename: str, default: str = "") -> str:
        path = self._get_path(filename)
        if not os.path.exists(path):
            with open(path, 'w', encoding='utf-8') as f:
                f.write(default)
            return default
        try:
            with open(path, 'r', encoding='utf-8') as f:
                return f.read().strip()
        except Exception as e:
            logging.error(f"Failed to load {filename}: {e}")
            return default

    def save_text(self, filename: str, data: str) -> bool:
        path = self._get_path(filename)
        temp_path = path + ".tmp"
        try:
            with open(temp_path, 'w', encoding='utf-8') as f:
                f.write(data)
            os.replace(temp_path, path)
            return True
        except Exception as e:
            logging.error(f"Failed to save {filename}: {e}")
            return False

    def get_user(self, user_id: int) -> Dict:
        if user_id in self._user_cache:
            return self._user_cache[user_id]
        users = self.load(Config.USER_DB_FILE, {})
        user_data = users.get(str(user_id), {})
        self._user_cache[user_id] = user_data
        return user_data

    def save_user(self, user_id: int, data: Dict) -> bool:
        users = self.load(Config.USER_DB_FILE, {})
        users[str(user_id)] = data
        success = self.save(Config.USER_DB_FILE, users)
        if success:
            self._user_cache[user_id] = data
        return success

    def get_user_lang(self, user_id: int) -> str:
        user = self.get_user(user_id)
        return user.get("lang", "ru")

    def set_user_lang(self, user_id: int, lang: str) -> bool:
        user = self.get_user(user_id)
        user["lang"] = lang
        return self.save_user(user_id, user)