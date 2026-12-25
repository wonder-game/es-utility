<?php

namespace WonderGame\EsUtility\HttpController\Admin;

use WonderGame\EsUtility\Common\Exception\HttpParamException;

/**
 * @property \App\Model\Admin\Package $Model
 */
trait PackageTrait
{
    protected function __search()
    {
        $where = [];

        $filter = $this->filter();
        // 如果分配了包权限但没有分配该包所属的游戏权限，同样是看不到此包的
        foreach (['gameid', 'pkgbnd'] as $col) {
            empty($filter[$col]) or $where[$col] = [$filter[$col], 'IN'];
        }
        empty($this->get['name']) or $where['concat(name," ",pkgbnd)'] = ["%{$this->get['name']}%", 'like'];

        return $this->_search($where);
    }

    public function _add($return = false)
    {
        if ($this->isHttpPost()) {
            $pkgbnd = $this->post['pkgbnd'];
            $count = $this->Model->where('pkgbnd', $pkgbnd)->count();
            if ($count > 0) {
                throw new HttpParamException('pkgbnd已存在： ' . $pkgbnd);
            }
        }
        return parent::_add($return);
    }

    public function _saveKeyValue($return = false)
    {
        // name 会作为 extension 的层级路径，只允许 a.b.c 形式，禁止把用户输入拼进代码执行
        $name = $this->post['name'] ?? '';
        if ( ! is_string($name) || ! preg_match('/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*$/', $name)) {
            throw new HttpParamException('name参数错误');
        }
        $kv = format_keyval($this->post['kv'] ?? []);
        $model = $this->Model->where('id', intval($this->post['id'] ?? 0))->get();
        if (empty($model)) {
            throw new HttpParamException('包不存在');
        }
        $extension = $model->getAttr('extension');
        is_array($extension) or $extension = [];

        // 由a.b.c 组装成 ['a']['b']['c']，按层级引用赋值，不再用 eval
        $ref = &$extension;
        foreach (explode('.', $name) as $seg) {
            if ( ! isset($ref[$seg]) || ! is_array($ref[$seg])) {
                $ref[$seg] = [];
            }
            $ref = &$ref[$seg];
        }
        $ref = $kv;
        unset($ref);

        $model->extension = $extension;
        $model->update();
        return $return ? $model->toArray() : $this->success();
    }


    // 检查pkgbnd是否已存在了
    public function _pkgbndExist($return = false)
    {
        $pkgbnd = $this->get['pkgbnd'];
        if (empty($pkgbnd)) {
            throw new HttpParamException('pkgbnd为空！');
        }
        $count = $this->Model->where('pkgbnd', $pkgbnd)->count();
        $data = ['count' => $count];
        return $return ? $data : $this->success($data);
    }

    public function _options($return = false)
    {
        // 除了extension外的所有字段
        $options = $this->Model->order('p.gameid', 'desc')
            ->order('p.sort', 'asc')
            ->field(['p.id', 'p.name', 'p.gameid', 'p.pkgbnd', 'p.os', 'p.sort'])
            ->alias('p')
            ->where('g.status', 1)
            ->join('game as g', 'p.gameid=g.id')
            ->all();
        return $return ? $options : $this->success($options);
    }
}
